<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\BankStatementLine;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentBatch;
use App\Models\Requisition;
use App\Models\SavingsRecord;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use DomainException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class PaymentOperationsService
{
    public function __construct(
        private readonly DocumentNumberService $numbers,
        private readonly PaymentService $payments,
        private readonly CashFlowForecastCalculator $forecast,
        private readonly BudgetService $budgets,
        private readonly WebhookDispatcher $webhooks
    ) {}

    /**
     * Schedule a future or immediate payment (supports partial payments).
     *
     * @param  array<string, mixed>  $data
     */
    public function schedule(Requisition $requisition, User $actor, array $data): Payment
    {
        if (! in_array($requisition->status, [
            Requisition::STATUS_RECEIVED,
            Requisition::STATUS_PARTIALLY_PAID,
            Requisition::STATUS_PAYMENT_FAILED,
        ], true)) {
            throw new DomainException('Payments can only be scheduled after goods receipt is confirmed.');
        }

        $amount = round((float) ($data['amount'] ?? 0), 2);
        if ($amount <= 0) {
            throw new DomainException('Payment amount must be greater than zero.');
        }

        $invoice = ! empty($data['invoice_id'])
            ? Invoice::query()->findOrFail($data['invoice_id'])
            : Invoice::query()->where('requisition_id', (string) $requisition->getKey())->orderBy('created_at', 'desc')->first();

        if ($invoice && (string) $invoice->requisition_id !== (string) $requisition->getKey()) {
            throw new DomainException('Selected invoice does not belong to this requisition.');
        }

        if ($invoice && (bool) config('boxq.matching.enforce_on_payment', true) && ! $invoice->isPayable()) {
            throw new DomainException('Invoice has a 3-way match exception and requires Finance Director override before scheduling payment.');
        }

        $currency = strtoupper((string) ($data['currency'] ?? 'IDR'));
        $fxRate = max(1.0, (float) ($requisition->exchange_rate ?: config('boxq.currency.default_idr_rate', 15500)));
        $amountIdr = $currency === 'USD' ? round($amount * $fxRate, 2) : $amount;

        $alreadyScheduledIdr = 0.0;
        $openPayments = Payment::query()
            ->where('requisition_id', (string) $requisition->getKey())
            ->whereIn('status', [Payment::STATUS_SCHEDULED, Payment::STATUS_PENDING, Payment::STATUS_PROCESSING])
            ->get();
        foreach ($openPayments as $op) {
            $opCurr = strtoupper((string) ($op->currency ?: 'IDR'));
            $alreadyScheduledIdr += $opCurr === 'USD' ? round((float) $op->amount * $fxRate, 2) : (float) $op->amount;
        }

        $remaining = max(0.0, round($requisition->remainingIdr() - $alreadyScheduledIdr, 2));
        $tolerance = max(0, (float) config('boxq.payments.tolerance', 1.0));

        if ($remaining <= 0) {
            throw new DomainException('This requisition has no unscheduled balance remaining.');
        }

        if ($amountIdr > $remaining + $tolerance) {
            throw new DomainException('Scheduled amount exceeds remaining unscheduled balance of Rp'.number_format($remaining, 0, ',', '.'));
        }

        $externalId = 'sched_'.$requisition->getKey().'_'.Str::uuid();

        return Payment::create([
            'requisition_id' => (string) $requisition->getKey(),
            'invoice_id' => $invoice ? (string) $invoice->getKey() : null,
            'purchase_order_id' => $invoice?->purchase_order_id,
            'external_id' => $externalId,
            'provider' => (string) ($data['payment_method'] ?? 'xendit'),
            'payment_method' => (string) ($data['payment_method'] ?? 'xendit'),
            'amount' => $amount,
            'currency' => $currency,
            'bank_code' => $requisition->vendor_bank_code,
            'account_number' => $requisition->vendor_account_number,
            'account_name' => $requisition->vendor_account_name,
            'status' => Payment::STATUS_SCHEDULED,
            'due_date' => $data['due_date'] ?? $invoice?->due_date?->toDateString() ?? now()->toDateString(),
            'scheduled_for' => $data['scheduled_for'] ?? now()->toDateString(),
            'notes' => isset($data['notes']) ? strip_tags((string) $data['notes']) : null,
            'retry_count' => 0,
            'created_by' => (string) $actor->getKey(),
        ]);
    }

    /**
     * Create a payment batch from scheduled/failed payment IDs.
     *
     * @param  array<int, string>  $paymentIds
     */
    public function createBatch(array $paymentIds, User $actor, ?string $scheduledDate = null, ?string $notes = null): PaymentBatch
    {
        $payments = Payment::query()
            ->whereIn('_id', $paymentIds)
            ->whereIn('status', [Payment::STATUS_SCHEDULED, Payment::STATUS_FAILED])
            ->whereNull('batch_id')
            ->get();

        if ($payments->isEmpty()) {
            throw new DomainException('No eligible unbatched scheduled or failed payments were found for this batch.');
        }

        $currencies = $payments->map(fn (Payment $p) => strtoupper((string) ($p->currency ?: 'IDR')))->unique()->values();
        if ($currencies->count() > 1) {
            throw new DomainException('All payments in a batch must share the same currency (cannot mix '.$currencies->implode(' and ').').');
        }

        $batchNumber = $this->numbers->next('payment_batch', 'PAYB');
        $totalAmount = round((float) $payments->sum('amount'), 2);
        $ids = $payments->map(fn (Payment $p) => (string) $p->getKey())->values()->all();

        $batch = PaymentBatch::create([
            'batch_number' => $batchNumber,
            'currency' => (string) ($currencies->first() ?: 'IDR'),
            'total_amount' => $totalAmount,
            'payment_count' => count($ids),
            'status' => PaymentBatch::STATUS_DRAFT,
            'scheduled_date' => $scheduledDate ?: now()->toDateString(),
            'notes' => $notes ? strip_tags($notes) : null,
            'payment_ids' => $ids,
            'created_by' => (string) $actor->getKey(),
            'created_by_name' => $actor->name,
        ]);

        Payment::query()->whereIn('_id', $ids)->update(['batch_id' => (string) $batch->getKey()]);

        return $batch;
    }

    public function approveBatch(PaymentBatch $batch, User $actor): PaymentBatch
    {
        if ($batch->status !== PaymentBatch::STATUS_DRAFT) {
            throw new DomainException('Only draft payment batches can be approved.');
        }

        $hasOtherApprovers = User::query()
            ->whereIn('role', [User::ROLE_ADMIN, User::ROLE_FINANCE, User::ROLE_VP])
            ->where('is_active', '!=', false)
            ->where('_id', '!=', $actor->getKey())
            ->exists();

        if ((string) $batch->created_by === (string) $actor->getKey() && $hasOtherApprovers) {
            throw new DomainException('Segregation of duties: the creator of a payment batch cannot approve it.');
        }

        $batch->status = PaymentBatch::STATUS_APPROVED;
        $batch->approved_by = (string) $actor->getKey();
        $batch->approved_by_name = $actor->name;
        $batch->approved_at = now();
        $batch->save();

        return $batch;
    }

    public function executeBatch(PaymentBatch $batch, User $actor): PaymentBatch
    {
        try {
            return Cache::lock('boxq:batch:'.$batch->getKey(), 30)->block(5, function () use ($batch, $actor) {
                $batch->refresh();

                if (! in_array($batch->status, [PaymentBatch::STATUS_APPROVED, PaymentBatch::STATUS_PARTIALLY_FAILED], true)) {
                    throw new DomainException('Payment batch must be approved before execution.');
                }

                $claimed = PaymentBatch::query()
                    ->where('_id', $batch->getKey())
                    ->whereIn('status', [PaymentBatch::STATUS_APPROVED, PaymentBatch::STATUS_PARTIALLY_FAILED])
                    ->update([
                        'status' => PaymentBatch::STATUS_PROCESSING,
                        'executed_at' => now(),
                    ]);

                if (! $claimed) {
                    throw new DomainException('Payment batch is already being executed.');
                }

                $batch->refresh();

                $payments = Payment::query()
                    ->where('batch_id', (string) $batch->getKey())
                    ->whereIn('status', [Payment::STATUS_SCHEDULED, Payment::STATUS_FAILED])
                    ->get();

                $failedCount = 0;
                $processingCount = 0;

                foreach ($payments as $payment) {
                    $requisition = Requisition::query()->find($payment->requisition_id);
                    if (! $requisition) {
                        $payment->update(['status' => Payment::STATUS_FAILED, 'failure_reason' => 'Requisition not found.']);
                        $failedCount++;

                        continue;
                    }

                    if ($payment->payment_method === 'manual' || $payment->payment_method === 'bank_transfer') {
                        try {
                            $this->completeManualPayment($payment, $requisition, $actor, $batch->batch_number);
                        } catch (DomainException $e) {
                            $payment->update(['status' => Payment::STATUS_FAILED, 'failure_reason' => $e->getMessage()]);
                            $failedCount++;
                        }

                        continue;
                    }

                    if (! (bool) config('boxq.payments.enabled')) {
                        $payment->update([
                            'status' => Payment::STATUS_FAILED,
                            'failure_reason' => 'Xendit payment gateway is disabled (BOXQ_PAYMENTS_ENABLED=false).',
                        ]);
                        $failedCount++;

                        continue;
                    }

                    try {
                        $fxRate = max(1.0, (float) ($requisition->exchange_rate ?: config('boxq.currency.default_idr_rate', 15500)));
                        $amountIdr = strtoupper((string) $payment->currency) === 'USD'
                            ? round((float) $payment->amount * $fxRate, 2)
                            : (float) $payment->amount;
                        $this->payments->initiate($requisition, $actor, $amountIdr, "Batch {$batch->batch_number}", $payment);
                        $processingCount++;
                    } catch (DomainException $e) {
                        $payment->update(['status' => Payment::STATUS_FAILED, 'failure_reason' => $e->getMessage()]);
                        $failedCount++;
                    }
                }

                $batch->status = match (true) {
                    $failedCount > 0 => PaymentBatch::STATUS_PARTIALLY_FAILED,
                    $processingCount > 0 => PaymentBatch::STATUS_PROCESSING,
                    default => PaymentBatch::STATUS_COMPLETED,
                };
                $batch->save();

                return $batch;
            });
        } catch (LockTimeoutException) {
            throw new DomainException('Another execution is already in progress for this payment batch.');
        }
    }

    public function retry(Payment $failedPayment, User $actor): Payment
    {
        if ($failedPayment->status !== Payment::STATUS_FAILED) {
            throw new DomainException('Only failed payments can be retried.');
        }

        $requisition = Requisition::query()->findOrFail($failedPayment->requisition_id);
        $fxRate = max(1.0, (float) ($requisition->exchange_rate ?: config('boxq.currency.default_idr_rate', 15500)));
        $amountIdr = strtoupper((string) ($failedPayment->currency ?: 'IDR')) === 'USD'
            ? round((float) $failedPayment->amount * $fxRate, 2)
            : (float) $failedPayment->amount;

        if ((bool) config('boxq.payments.enabled') && $failedPayment->payment_method === 'xendit') {
            $newPayment = $this->payments->initiate(
                $requisition,
                $actor,
                $amountIdr,
                'Retry of payment '.$failedPayment->external_id
            );
            $newPayment->parent_payment_id = (string) $failedPayment->getKey();
            $newPayment->retry_count = ((int) ($failedPayment->retry_count ?? 0)) + 1;
            $newPayment->invoice_id = $failedPayment->invoice_id;
            $newPayment->save();

            $failedPayment->status = 'superseded';
            $failedPayment->save();

            return $newPayment;
        }

        $retried = Payment::create([
            'requisition_id' => (string) $requisition->getKey(),
            'invoice_id' => $failedPayment->invoice_id,
            'purchase_order_id' => $failedPayment->purchase_order_id,
            'external_id' => 'retry_'.$requisition->getKey().'_'.Str::uuid(),
            'provider' => $failedPayment->provider ?: 'manual',
            'payment_method' => $failedPayment->payment_method ?: 'bank_transfer',
            'amount' => (float) $failedPayment->amount,
            'currency' => $failedPayment->currency ?: 'IDR',
            'bank_code' => $requisition->vendor_bank_code,
            'account_number' => $requisition->vendor_account_number,
            'account_name' => $requisition->vendor_account_name,
            'status' => Payment::STATUS_SCHEDULED,
            'due_date' => now()->toDateString(),
            'scheduled_for' => now()->toDateString(),
            'parent_payment_id' => (string) $failedPayment->getKey(),
            'retry_count' => ((int) ($failedPayment->retry_count ?? 0)) + 1,
            'created_by' => (string) $actor->getKey(),
        ]);

        $failedPayment->status = 'superseded';
        $failedPayment->save();

        return $retried;
    }

    public function generateRemittancePdf(Payment $payment): string
    {
        $requisition = Requisition::query()->find($payment->requisition_id);
        $invoice = $payment->invoice_id ? Invoice::query()->find($payment->invoice_id) : null;

        $pdf = Pdf::loadView('pdf.remittance', [
            'payment' => $payment,
            'requisition' => $requisition,
            'invoice' => $invoice,
        ]);

        $path = 'remittances/REM-'.strtoupper(substr((string) $payment->getKey(), -8)).'.pdf';
        Storage::disk(config('boxq.attachments.disk'))->put($path, $pdf->output());

        $payment->remittance_pdf_path = $path;
        $payment->save();

        return $path;
    }

    /**
     * Import bank statement lines and auto-match against unreconciled completed payments.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array{imported: int, auto_matched: int, lines: array<int, BankStatementLine>}
     */
    public function importBankStatement(array $rows, User $actor): array
    {
        $batchId = 'stmt_'.now()->format('YmdHis').'_'.Str::random(6);
        $imported = [];
        $autoMatched = 0;

        $candidates = Payment::query()
            ->where('status', Payment::STATUS_COMPLETED)
            ->whereNull('reconciled_at')
            ->get();

        foreach ($rows as $row) {
            $line = BankStatementLine::create([
                'import_batch_id' => $batchId,
                'transaction_date' => $row['transaction_date'] ?? now()->toDateString(),
                'reference' => trim((string) ($row['reference'] ?? '')),
                'description' => strip_tags((string) ($row['description'] ?? '')),
                'amount' => round((float) ($row['amount'] ?? 0), 2),
                'currency' => strtoupper((string) ($row['currency'] ?? 'IDR')),
                'status' => BankStatementLine::STATUS_UNMATCHED,
            ]);

            $matched = $this->findAutoMatchPayment($line, $candidates);
            if ($matched) {
                $this->reconcileLine($line, $matched, $actor);
                $candidates = $candidates->reject(fn (Payment $p) => (string) $p->getKey() === (string) $matched->getKey());
                $autoMatched++;
            }

            $imported[] = $line->fresh();
        }

        return [
            'imported' => count($imported),
            'auto_matched' => $autoMatched,
            'lines' => $imported,
        ];
    }

    public function reconcileLine(BankStatementLine $line, Payment $payment, User $actor): BankStatementLine
    {
        if ($line->status !== BankStatementLine::STATUS_UNMATCHED) {
            throw new DomainException('This bank statement line has already been reconciled.');
        }

        if ($payment->status !== Payment::STATUS_COMPLETED) {
            throw new DomainException('Only completed payments can be matched against a bank statement line.');
        }

        $lineCurrency = strtoupper((string) ($line->currency ?: 'IDR'));
        $paymentCurrency = strtoupper((string) ($payment->currency ?: 'IDR'));
        if ($lineCurrency !== $paymentCurrency) {
            throw new DomainException("Currency mismatch: statement line is {$lineCurrency} but payment is {$paymentCurrency}.");
        }

        $tolerance = $lineCurrency === 'USD' ? 0.05 : max(1.0, (float) config('boxq.payments.tolerance', 1.0));
        if (abs((float) $line->amount - (float) $payment->amount) > $tolerance) {
            throw new DomainException('Bank statement line amount does not match the payment amount.');
        }

        $line->matched_payment_id = (string) $payment->getKey();
        $line->matched_by = $actor->name;
        $line->matched_at = now();
        $line->status = BankStatementLine::STATUS_MATCHED;
        $line->save();

        $payment->status = Payment::STATUS_RECONCILED;
        $payment->reconciled_at = now();
        $payment->reconciled_by = $actor->name;
        $payment->bank_statement_ref = $line->reference ?: (string) $line->getKey();
        $payment->save();

        $requisition = Requisition::query()->find($payment->requisition_id);
        if ($requisition && $requisition->status === Requisition::STATUS_PAID) {
            $requisition->status = Requisition::STATUS_RECONCILED;
            $requisition->reconciled_by = $actor->name;
            $requisition->reconciled_at = now();
            $requisition->save();

            AuditLog::create([
                'requisition_id' => (string) $requisition->getKey(),
                'user_id' => (string) $actor->getKey(),
                'user_name' => $actor->name,
                'action' => 'Bank Reconciled (Ref: '.$payment->bank_statement_ref.')',
            ]);
        }

        return $line;
    }

    /**
     * @return array<string, mixed>
     */
    public function cashFlowForecast(): array
    {
        $obligations = [];
        $coveredReqIds = [];

        $scheduled = Payment::query()
            ->whereIn('status', [Payment::STATUS_SCHEDULED, Payment::STATUS_PENDING, Payment::STATUS_PROCESSING])
            ->get();

        foreach ($scheduled as $payment) {
            $coveredReqIds[] = (string) $payment->requisition_id;
            $obligations[] = [
                'due_date' => $payment->scheduled_for?->toDateString() ?? $payment->due_date?->toDateString() ?? now()->toDateString(),
                'amount' => (float) $payment->amount,
                'currency' => (string) ($payment->currency ?: 'IDR'),
                'source' => 'scheduled_payment',
            ];
        }

        $openInvoices = Invoice::query()
            ->whereIn('status', [Invoice::STATUS_SUBMITTED, Invoice::STATUS_APPROVED_FOR_PAYMENT, Invoice::STATUS_PARTIALLY_PAID])
            ->get();

        foreach ($openInvoices as $inv) {
            if (in_array((string) $inv->requisition_id, $coveredReqIds, true)) {
                continue;
            }
            $rem = $inv->remainingAmount();
            if ($rem > 0) {
                $obligations[] = [
                    'due_date' => $inv->due_date?->toDateString() ?? now()->addDays(14)->toDateString(),
                    'amount' => $rem,
                    'currency' => (string) ($inv->currency ?: 'IDR'),
                    'source' => 'open_invoice',
                ];
            }
        }

        $fxRate = max(1.0, (float) config('boxq.currency.default_idr_rate', 15500));

        return $this->forecast->calculate($obligations, null, $fxRate);
    }

    private function completeManualPayment(Payment $payment, Requisition $requisition, User $actor, string $ref): void
    {
        $tolerance = max(0, (float) config('boxq.payments.tolerance', 1.0));
        $fxRate = max(1.0, (float) ($requisition->exchange_rate ?: config('boxq.currency.default_idr_rate', 15500)));
        $paymentCurrency = strtoupper((string) ($payment->currency ?: 'IDR'));
        $amountIdr = $paymentCurrency === 'USD'
            ? round((float) $payment->amount * $fxRate, 2)
            : round((float) $payment->amount, 2);

        $remainingIdr = $requisition->remainingIdr();
        if ($remainingIdr <= 0 || $amountIdr > $remainingIdr + $tolerance) {
            throw new DomainException('Payment amount exceeds remaining balance for this requisition.');
        }

        $payment->status = Payment::STATUS_COMPLETED;
        $payment->reference_number = $ref;
        $payment->paid_at = now();
        $payment->save();

        $requisition->amount_paid = round((float) $requisition->amount_paid + $amountIdr, 2);
        $requisition->paid_by = $actor->name;
        $requisition->paid_at = now();
        $requisition->status = ($requisition->amount_paid + $tolerance >= $requisition->expectedInvoiceIdr())
            ? Requisition::STATUS_PAID
            : Requisition::STATUS_PARTIALLY_PAID;
        $requisition->save();

        if ($requisition->status === Requisition::STATUS_PAID) {
            $this->budgets->consume($requisition);
            $actualPaidUsd = round(((float) $requisition->amount_paid) / $fxRate, 2);
            foreach (SavingsRecord::query()->where('requisition_id', (string) $requisition->getKey())->get() as $record) {
                $record->actual_paid_usd = $actualPaidUsd;
                $record->realized_savings_usd = round(max(0.0, (float) $record->baseline_amount_usd - $actualPaidUsd), 2);
                $record->save();
            }
        }

        $this->webhooks->dispatchEvent('payment.completed', [
            'requisition_id' => (string) $requisition->getKey(),
            'payment_id' => (string) $payment->getKey(),
            'amount' => (float) $payment->amount,
            'currency' => $paymentCurrency,
            'reference' => $ref,
            'summary' => "Manual payment completed ({$paymentCurrency} {$payment->amount}) via batch {$ref}.",
        ]);

        if ($payment->invoice_id && ($invoice = Invoice::query()->find($payment->invoice_id))) {
            $invCurrency = strtoupper((string) ($invoice->currency ?: 'USD'));
            $paidInInvoiceCurrency = match (true) {
                $paymentCurrency === $invCurrency => (float) $payment->amount,
                $paymentCurrency === 'IDR' && $invCurrency === 'USD' => round((float) $payment->amount / $fxRate, 2),
                $paymentCurrency === 'USD' && $invCurrency === 'IDR' => round((float) $payment->amount * $fxRate, 2),
                default => (float) $payment->amount,
            };

            $invTolerance = $invCurrency === 'USD' ? 0.05 : $tolerance;
            $invoice->amount_paid = round((float) ($invoice->amount_paid ?? 0) + $paidInInvoiceCurrency, 2);
            $invoice->status = $invoice->remainingAmount() <= $invTolerance
                ? Invoice::STATUS_PAID
                : Invoice::STATUS_PARTIALLY_PAID;
            $invoice->save();
        }
    }

    private function findAutoMatchPayment(BankStatementLine $line, $candidates): ?Payment
    {
        foreach ($candidates as $payment) {
            if ($line->reference !== '' && (
                strcasecmp($line->reference, (string) $payment->external_id) === 0
                || ($payment->reference_number && strcasecmp($line->reference, (string) $payment->reference_number) === 0)
            )) {
                return $payment;
            }
        }

        $lineDate = $line->transaction_date ? Carbon::parse($line->transaction_date) : null;

        foreach ($candidates as $payment) {
            $amountMatches = abs((float) $payment->amount - (float) $line->amount) <= 1.0;
            if (! $amountMatches) {
                continue;
            }

            if ($lineDate && $payment->paid_at) {
                if (abs($lineDate->diffInDays($payment->paid_at, false)) <= 2) {
                    return $payment;
                }
            } else {
                return $payment;
            }
        }

        return null;
    }
}
