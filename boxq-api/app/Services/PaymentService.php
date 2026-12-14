<?php

namespace App\Services;

use App\Models\Payment;
use App\Models\Requisition;
use App\Models\User;
use DomainException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class PaymentService
{
    public function __construct(
        private readonly RequisitionNotifier $notifier,
        private readonly BudgetService $budgets
    ) {}

    public function initiate(Requisition $requisition, User $user, float $amount, ?string $note = null, ?Payment $existingPayment = null): Payment
    {
        if (! (bool) config('boxq.payments.enabled')) {
            throw new DomainException('Payment gateway is disabled.');
        }

        $secretKey = (string) config('services.xendit.secret_key');

        if ($secretKey === '') {
            throw new DomainException('Payment gateway is not configured.');
        }

        $amount = (int) round($amount);

        if ($amount <= 0) {
            throw new DomainException('Payment amount must be greater than zero.');
        }

        try {
            return Cache::lock('boxq:payment:'.(string) $requisition->getKey(), 30)->block(5, function () use ($requisition, $user, $amount, $note, $secretKey, $existingPayment) {
                return $this->initiateLocked($requisition, $user, $amount, $note, $secretKey, $existingPayment);
            });
        } catch (LockTimeoutException) {
            throw new DomainException('Another payment attempt is in progress. Please retry shortly.');
        }
    }

    private function initiateLocked(Requisition $requisition, User $user, int $amount, ?string $note, string $secretKey, ?Payment $existingPayment = null): Payment
    {
        $requisition = Requisition::query()->findOrFail($requisition->getKey());

        if (! in_array($requisition->status, [
            Requisition::STATUS_RECEIVED,
            Requisition::STATUS_PARTIALLY_PAID,
            Requisition::STATUS_PAYMENT_FAILED,
        ], true)) {
            throw new DomainException('This requisition is not ready for payment.');
        }

        if (empty($requisition->invoice_attachment) || empty($requisition->vendor_bank_code) || empty($requisition->vendor_account_number)) {
            throw new DomainException('The invoice and vendor bank details must be on file before paying.');
        }

        $remaining = $requisition->remainingIdr();
        $tolerance = max(0, (float) config('boxq.payments.tolerance'));

        if ($remaining <= 0) {
            throw new DomainException('This requisition has no outstanding balance.');
        }

        if ($amount > $remaining + $tolerance) {
            throw new DomainException('Payment amount exceeds the remaining balance of Rp'.number_format($remaining, 0, ',', '.'));
        }

        $inFlightQuery = Payment::query()
            ->where('requisition_id', (string) $requisition->getKey())
            ->whereIn('status', [Payment::STATUS_PENDING, Payment::STATUS_PROCESSING]);

        if ($existingPayment) {
            $inFlightQuery->where('_id', '!=', $existingPayment->getKey());
        }

        if ($inFlightQuery->exists()) {
            throw new DomainException('A payment is already being processed for this requisition.');
        }

        $externalId = 'req_'.$requisition->getKey().'_'.Str::uuid();

        if ($existingPayment) {
            $existingPayment->fill([
                'external_id' => $externalId,
                'provider' => 'xendit',
                'amount' => $amount,
                'currency' => 'IDR',
                'bank_code' => $requisition->vendor_bank_code,
                'account_number' => $requisition->vendor_account_number,
                'account_name' => $requisition->vendor_account_name,
                'status' => Payment::STATUS_PENDING,
                'failure_reason' => null,
            ]);
            $existingPayment->save();
            $payment = $existingPayment;
        } else {
            $payment = Payment::create([
                'requisition_id' => (string) $requisition->getKey(),
                'external_id' => $externalId,
                'provider' => 'xendit',
                'amount' => $amount,
                'currency' => 'IDR',
                'bank_code' => $requisition->vendor_bank_code,
                'account_number' => $requisition->vendor_account_number,
                'account_name' => $requisition->vendor_account_name,
                'status' => Payment::STATUS_PENDING,
                'created_by' => (string) $user->getKey(),
            ]);
        }

        try {
            $response = Http::withBasicAuth($secretKey, '')
                ->timeout(30)
                ->retry(2, 200)
                ->acceptJson()
                ->post(rtrim((string) config('services.xendit.base_url'), '/').'/disbursements', [
                    'external_id' => $externalId,
                    'bank_code' => $requisition->vendor_bank_code,
                    'account_holder_name' => $requisition->vendor_account_name,
                    'account_number' => $requisition->vendor_account_number,
                    'description' => 'Payment for requisition #'.substr((string) $requisition->getKey(), -8),
                    'amount' => $amount,
                ]);
        } catch (Throwable $exception) {
            $message = 'Payment gateway is unreachable.';
            $this->markFailed($requisition, $payment, $message);

            Log::error('Xendit disbursement request failed.', [
                'error' => $exception->getMessage(),
                'requisition_id' => (string) $requisition->getKey(),
            ]);

            throw new DomainException($message);
        }

        if ($response->failed()) {
            $message = (string) ($response->json('message') ?: 'Payment gateway rejected the transfer.');
            $this->markFailed($requisition, $payment, $message, $response->json() ?: []);

            throw new DomainException('Payment Gateway Error: '.$message);
        }

        $data = $response->json() ?: [];

        $payment->update([
            'status' => Payment::STATUS_PROCESSING,
            'provider_id' => $data['id'] ?? null,
            'provider_status' => $data['status'] ?? null,
            'raw_response' => $data,
        ]);

        $requisition->xendit_disbursement_id = $data['id'] ?? null;
        $requisition->status = Requisition::STATUS_PROCESSING_PAYMENT;
        $requisition->paid_by = $user->name;
        $requisition->paid_at = now();
        $requisition->payment_failure_reason = null;

        if ($note) {
            $requisition->reason = $note;
        }

        $requisition->save();

        $this->notifier->paymentInitiated($requisition);

        return $payment;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function handleCallback(array $payload): void
    {
        $externalId = (string) ($payload['external_id'] ?? '');
        $providerStatus = strtoupper((string) ($payload['status'] ?? ''));

        if ($externalId === '' || $providerStatus === '') {
            throw new DomainException('Invalid webhook payload.');
        }

        $payment = Payment::query()->where('external_id', $externalId)->first();

        if (! $payment) {
            Log::warning('Received Xendit callback for an unknown payment.', ['external_id' => $externalId]);

            return;
        }

        $requisition = Requisition::query()->find($payment->requisition_id);

        if (! $requisition) {
            Log::warning('Received Xendit callback for a missing requisition.', [
                'external_id' => $externalId,
                'requisition_id' => $payment->requisition_id,
            ]);

            return;
        }

        if (! in_array($providerStatus, ['COMPLETED', 'FAILED'], true)) {
            $payment->update([
                'status' => Payment::STATUS_PROCESSING,
                'provider_status' => $providerStatus,
                'raw_response' => $payload,
            ]);

            return;
        }

        $claimed = Payment::query()
            ->where('_id', $payment->getKey())
            ->whereIn('status', [Payment::STATUS_PENDING, Payment::STATUS_PROCESSING])
            ->update([
                'status' => $providerStatus === 'COMPLETED' ? Payment::STATUS_COMPLETED : Payment::STATUS_FAILED,
                'provider_status' => $providerStatus,
                'raw_response' => $payload,
                'failure_reason' => $providerStatus === 'FAILED'
                    ? (string) ($payload['failure_reason'] ?? $payload['failure_code'] ?? 'Payment failed.')
                    : null,
                'paid_at' => $providerStatus === 'COMPLETED' ? now() : null,
            ]);

        if (! $claimed) {
            return;
        }

        $payment->refresh();

        if ($providerStatus === 'COMPLETED') {
            $callbackAmount = isset($payload['amount']) ? (float) $payload['amount'] : null;
            $tolerance = max(0, (float) config('boxq.payments.tolerance'));

            if ($callbackAmount !== null && abs($callbackAmount - (float) $payment->amount) > $tolerance) {
                Log::warning('Xendit callback amount does not match the initiated payment amount.', [
                    'external_id' => $externalId,
                    'payment_amount' => $payment->amount,
                    'callback_amount' => $callbackAmount,
                ]);
            }

            $requisition->amount_paid = round((float) $requisition->amount_paid + (float) $payment->amount, 2);
            $requisition->status = $requisition->amount_paid + $tolerance >= $requisition->expectedInvoiceIdr()
                ? Requisition::STATUS_PAID
                : Requisition::STATUS_PARTIALLY_PAID;
            $requisition->payment_failure_reason = null;
            $requisition->save();

            if ($requisition->status === Requisition::STATUS_PAID) {
                $this->budgets->consume($requisition);
            }

            $this->notifier->paid($requisition);

            return;
        }

        $reason = (string) ($payload['failure_reason'] ?? $payload['failure_code'] ?? 'Payment failed.');
        $requisition->status = Requisition::STATUS_PAYMENT_FAILED;
        $requisition->payment_failure_reason = $reason;
        $requisition->save();

        $this->notifier->paymentFailed($requisition, $reason);
    }

    /**
     * @param  array<string, mixed>  $response
     */
    private function markFailed(Requisition $requisition, Payment $payment, string $message, array $response = []): void
    {
        $payment->update([
            'status' => Payment::STATUS_FAILED,
            'failure_reason' => $message,
            'raw_response' => $response,
        ]);

        $requisition->status = Requisition::STATUS_PAYMENT_FAILED;
        $requisition->payment_failure_reason = $message;
        $requisition->save();

        $this->notifier->paymentFailed($requisition, $message);
    }
}
