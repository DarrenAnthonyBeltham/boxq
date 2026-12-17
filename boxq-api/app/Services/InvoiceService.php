<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\PurchaseOrder;
use App\Models\Requisition;
use App\Models\User;
use App\Models\Vendor;
use Carbon\Carbon;
use DomainException;
use Illuminate\Http\UploadedFile;

class InvoiceService
{
    public function __construct(
        private readonly ThreeWayMatchEvaluator $matcher,
        private readonly GoodsReceiptService $grnService
    ) {}

    /**
     * Detect exact invoice number, file hash, or fuzzy amount/date duplicates.
     *
     * @return array<int, array<string, mixed>>
     */
    public function detectDuplicates(
        ?string $vendorId,
        ?string $invoiceNumber,
        ?string $fileHash,
        float $totalAmount,
        ?string $issueDate,
        ?string $excludeInvoiceId = null
    ): array {
        $flags = [];
        $normNumber = Invoice::normalizeNumber($invoiceNumber);

        if ($normNumber !== null) {
            $q = Invoice::query()->where('invoice_number_normalized', $normNumber);
            if ($vendorId) {
                $q->where('vendor_id', $vendorId);
            }
            if ($excludeInvoiceId) {
                $q->where('_id', '!=', $excludeInvoiceId);
            }
            if ($dup = $q->first()) {
                $flags[] = [
                    'type' => 'duplicate_invoice_number',
                    'message' => "Duplicate invoice number '{$invoiceNumber}' already exists for this vendor.",
                    'existing_invoice_id' => (string) $dup->getKey(),
                ];
            }
        }

        if ($fileHash !== null && $fileHash !== '') {
            $q = Invoice::query()->where('file_hash_sha256', $fileHash);
            if ($excludeInvoiceId) {
                $q->where('_id', '!=', $excludeInvoiceId);
            }
            if ($dup = $q->first()) {
                $flags[] = [
                    'type' => 'duplicate_file_hash',
                    'message' => 'An identical invoice document (matching SHA-256 hash) was already uploaded.',
                    'existing_invoice_id' => (string) $dup->getKey(),
                ];
            }
        }

        if ($vendorId && $totalAmount > 0 && $issueDate) {
            $parsed = Carbon::parse($issueDate);
            $q = Invoice::query()
                ->where('vendor_id', $vendorId)
                ->where('total_amount', $totalAmount)
                ->where('issue_date', '>=', $parsed->copy()->subDays(7))
                ->where('issue_date', '<=', $parsed->copy()->addDays(7));
            if ($excludeInvoiceId) {
                $q->where('_id', '!=', $excludeInvoiceId);
            }
            if ($dup = $q->first()) {
                $flags[] = [
                    'type' => 'fuzzy_duplicate',
                    'message' => 'Another invoice from the same vendor with the exact same total exists within 7 days.',
                    'existing_invoice_id' => (string) $dup->getKey(),
                ];
            }
        }

        return $flags;
    }

    /**
     * Create an invoice, run 3-way matching, and sync summary fields onto the requisition.
     *
     * @param  array<string, mixed>  $data
     */
    public function createAndMatch(
        Requisition $requisition,
        User $actor,
        array $data,
        ?UploadedFile $file = null
    ): Invoice {
        if (! in_array($requisition->status, [
            Requisition::STATUS_PO_CREATED,
            Requisition::STATUS_RECEIVED,
            Requisition::STATUS_PARTIALLY_PAID,
            Requisition::STATUS_PAYMENT_FAILED,
            Requisition::STATUS_PROCESSING_PAYMENT,
        ], true)) {
            throw new DomainException('Invoices can only be recorded for active purchase orders before final payment.');
        }

        $po = PurchaseOrder::query()
            ->where('requisition_id', (string) $requisition->getKey())
            ->where('status', '!=', PurchaseOrder::STATUS_CANCELLED)
            ->orderBy('created_at', 'desc')
            ->first();
        $vendorId = $po?->vendor_id ? (string) $po->vendor_id : null;

        if ($actor->isVendor()) {
            $this->guardVendorBankChange($requisition, $vendorId, $data);
        }

        $filePath = null;
        $fileHash = null;
        if ($file) {
            $fileHash = hash_file('sha256', $file->getRealPath()) ?: null;
            $filePath = $file->store('invoices', config('boxq.attachments.disk'));
        }

        $invoiceNumber = trim((string) ($data['invoice_number'] ?? ('INV-'.strtoupper(substr((string) $requisition->getKey(), -6)).'-'.now()->format('ymdHis'))));
        $issueDate = isset($data['issue_date']) ? (string) $data['issue_date'] : now()->toDateString();
        $dueDate = isset($data['due_date']) ? (string) $data['due_date'] : now()->addDays(30)->toDateString();

        $poLines = $this->resolvePoLines($requisition, $po);
        $items = isset($data['items']) && is_array($data['items']) && $data['items'] !== []
            ? $data['items']
            : array_map(fn ($l) => [
                'po_line_id' => $l['line_id'],
                'name' => $l['name'],
                'qty' => $l['qty'],
                'unit_price' => $l['unit_price'],
                'line_total' => round($l['qty'] * $l['unit_price'], 2),
            ], $poLines);

        $subtotal = isset($data['subtotal'])
            ? (float) $data['subtotal']
            : round((float) collect($items)->sum(fn ($i) => (float) ($i['qty'] ?? 0) * (float) ($i['unit_price'] ?? $i['price'] ?? 0)), 2);
        $taxAmount = isset($data['tax_amount']) ? (float) $data['tax_amount'] : (float) ($requisition->tax_amount ?? 0);
        $totalAmount = isset($data['total_amount'])
            ? (float) $data['total_amount']
            : round($subtotal + $taxAmount, 2);

        $duplicates = $this->detectDuplicates($vendorId, $invoiceNumber, $fileHash, $totalAmount, $issueDate);

        $grnMap = $this->grnService->acceptedQuantitiesMap($requisition, $po);
        $priorInvoicedMap = $this->priorInvoicedQuantitiesMap($requisition, $po);
        $poTotal = $po ? (float) $po->total_amount : (float) $requisition->total_price;
        $amountTolerance = $requisition->currency === 'IDR'
            ? (float) config('boxq.matching.amount_tolerance_usd', 5.0) * max((float) $requisition->exchange_rate, 1)
            : (float) config('boxq.matching.amount_tolerance_usd', 5.0);

        $report = $this->matcher->evaluate(
            $poLines,
            $grnMap,
            $items,
            $poTotal,
            $totalAmount,
            [
                'price_tolerance_pct' => (float) config('boxq.matching.price_tolerance_pct', 2.0),
                'qty_tolerance_pct' => (float) config('boxq.matching.qty_tolerance_pct', 0.0),
                'amount_tolerance' => $amountTolerance,
            ],
            $duplicates,
            $priorInvoicedMap
        );

        $matchStatus = (string) $report['match_status'];

        $invoice = Invoice::create([
            'invoice_number' => $invoiceNumber,
            'vendor_id' => $vendorId,
            'vendor_name' => $po?->vendor_name ?? $requisition->vendor_account_name,
            'purchase_order_id' => $po ? (string) $po->getKey() : null,
            'requisition_id' => (string) $requisition->getKey(),
            'currency' => (string) ($data['currency'] ?? $requisition->currency ?? 'USD'),
            'issue_date' => $issueDate,
            'due_date' => $dueDate,
            'subtotal' => $subtotal,
            'tax_amount' => $taxAmount,
            'total_amount' => $totalAmount,
            'amount_paid' => 0.0,
            'file_path' => $filePath,
            'file_hash_sha256' => $fileHash,
            'vendor_bank_code' => $data['vendor_bank_code'] ?? $requisition->vendor_bank_code,
            'vendor_account_number' => $data['vendor_account_number'] ?? $requisition->vendor_account_number,
            'vendor_account_name' => $data['vendor_account_name'] ?? $requisition->vendor_account_name,
            'items' => $items,
            'match_status' => $matchStatus,
            'match_report' => $report,
            'status' => in_array($matchStatus, [Invoice::MATCH_MATCHED, Invoice::MATCH_TOLERANCE], true)
                ? Invoice::STATUS_APPROVED_FOR_PAYMENT
                : Invoice::STATUS_SUBMITTED,
            'created_by' => (string) $actor->getKey(),
        ]);

        // Keep legacy Requisition invoice fields synced for existing workflows.
        if ($filePath) {
            $requisition->invoice_attachment = $filePath;
        }
        $requisition->invoice_amount = $totalAmount;
        if (! empty($data['vendor_bank_code'])) {
            $requisition->vendor_bank_code = $data['vendor_bank_code'];
        }
        if (! empty($data['vendor_account_number'])) {
            $requisition->vendor_account_number = $data['vendor_account_number'];
        }
        if (! empty($data['vendor_account_name'])) {
            $requisition->vendor_account_name = $data['vendor_account_name'];
        }
        $requisition->save();

        return $invoice;
    }

    public function rematch(Invoice $invoice): Invoice
    {
        if (in_array($invoice->status, [Invoice::STATUS_PAID, Invoice::STATUS_PARTIALLY_PAID], true)) {
            throw new DomainException('Paid or partially paid invoices cannot be re-matched.');
        }

        $requisition = Requisition::query()->findOrFail($invoice->requisition_id);
        $po = $invoice->purchase_order_id
            ? PurchaseOrder::query()->find($invoice->purchase_order_id)
            : PurchaseOrder::query()
                ->where('requisition_id', (string) $requisition->getKey())
                ->where('status', '!=', PurchaseOrder::STATUS_CANCELLED)
                ->orderBy('created_at', 'desc')
                ->first();

        $poLines = $this->resolvePoLines($requisition, $po);
        $grnMap = $this->grnService->acceptedQuantitiesMap($requisition, $po);
        $priorInvoicedMap = $this->priorInvoicedQuantitiesMap($requisition, $po, (string) $invoice->getKey());
        $duplicates = $this->detectDuplicates(
            $invoice->vendor_id ? (string) $invoice->vendor_id : null,
            $invoice->invoice_number,
            $invoice->file_hash_sha256,
            (float) $invoice->total_amount,
            $invoice->issue_date?->toDateString(),
            (string) $invoice->getKey()
        );

        $poTotal = $po ? (float) $po->total_amount : (float) $requisition->total_price;
        $amountTolerance = $requisition->currency === 'IDR'
            ? (float) config('boxq.matching.amount_tolerance_usd', 5.0) * max((float) $requisition->exchange_rate, 1)
            : (float) config('boxq.matching.amount_tolerance_usd', 5.0);

        $report = $this->matcher->evaluate(
            $poLines,
            $grnMap,
            (array) ($invoice->items ?? []),
            $poTotal,
            (float) $invoice->total_amount,
            [
                'price_tolerance_pct' => (float) config('boxq.matching.price_tolerance_pct', 2.0),
                'qty_tolerance_pct' => (float) config('boxq.matching.qty_tolerance_pct', 0.0),
                'amount_tolerance' => $amountTolerance,
            ],
            $duplicates,
            $priorInvoicedMap
        );

        $invoice->match_status = (string) $report['match_status'];
        $invoice->match_report = $report;
        if (in_array($invoice->match_status, [Invoice::MATCH_MATCHED, Invoice::MATCH_TOLERANCE], true)) {
            if ($invoice->status === Invoice::STATUS_SUBMITTED) {
                $invoice->status = Invoice::STATUS_APPROVED_FOR_PAYMENT;
            }
        } elseif ($invoice->status === Invoice::STATUS_APPROVED_FOR_PAYMENT) {
            $invoice->status = Invoice::STATUS_SUBMITTED;
        }
        $invoice->save();

        return $invoice;
    }

    public function overrideMatch(Invoice $invoice, User $actor, string $reason, ?string $ip = null): Invoice
    {
        if (! $actor->isAdmin() && ! $actor->isFinance()) {
            throw new DomainException('Only Finance or Admin can override a 3-way match exception.');
        }

        $invoice->match_status = Invoice::MATCH_OVERRIDE;
        $invoice->status = Invoice::STATUS_APPROVED_FOR_PAYMENT;
        $invoice->override_by = (string) $actor->getKey();
        $invoice->override_by_name = $actor->name;
        $invoice->override_reason = strip_tags($reason);
        $invoice->override_at = now();
        $invoice->save();

        AuditLog::create([
            'requisition_id' => (string) $invoice->requisition_id,
            'user_id' => (string) $actor->getKey(),
            'user_name' => $actor->name,
            'ip_address' => $ip,
            'action' => 'Overrode 3-Way Match Exception ('.$invoice->invoice_number.')',
            'changes' => [
                'override_reason' => ['old' => null, 'new' => $invoice->override_reason],
            ],
        ]);

        return $invoice;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    /**
     * Sum quantities already invoiced on prior non-rejected invoices for the same requisition/PO.
     *
     * @return array<string, float>
     */
    private function priorInvoicedQuantitiesMap(Requisition $requisition, ?PurchaseOrder $po, ?string $excludeInvoiceId = null): array
    {
        $query = Invoice::query()
            ->where('requisition_id', (string) $requisition->getKey())
            ->where('status', '!=', Invoice::STATUS_DISPUTED);

        if ($po) {
            $query->where(function ($q) use ($po) {
                $q->where('purchase_order_id', (string) $po->getKey())
                    ->orWhereNull('purchase_order_id');
            });
        }
        if ($excludeInvoiceId) {
            $query->where('_id', '!=', $excludeInvoiceId);
        }

        $map = [];
        foreach ($query->get() as $inv) {
            foreach ((array) ($inv->items ?? []) as $item) {
                $qty = (float) ($item['qty'] ?? 0);
                if (! empty($item['po_line_id'])) {
                    $lid = (string) $item['po_line_id'];
                    $map[$lid] = ($map[$lid] ?? 0.0) + $qty;
                }
                $name = strtolower(trim((string) preg_replace('/\s+/', ' ', (string) ($item['name'] ?? ''))));
                if ($name !== '') {
                    $map[$name] = ($map[$name] ?? 0.0) + $qty;
                }
            }
        }

        return $map;
    }

    /**
     * Prevent unapproved vendor payout bank hijack when verified bank accounts exist.
     *
     * @param  array<string, mixed>  $data
     */
    private function guardVendorBankChange(Requisition $requisition, ?string $vendorId, array $data): void
    {
        $incomingBank = trim((string) ($data['vendor_bank_code'] ?? ''));
        $incomingAcct = trim((string) ($data['vendor_account_number'] ?? ''));

        if ($incomingBank === '' || $incomingAcct === '') {
            return;
        }

        if ($vendorId && ($vendor = Vendor::query()->find($vendorId))) {
            $registered = (array) ($vendor->bank_accounts ?? []);
            if ($registered !== []) {
                $matched = collect($registered)->contains(function ($acct) use ($incomingBank, $incomingAcct) {
                    return strcasecmp((string) ($acct['bank_code'] ?? ''), $incomingBank) === 0
                        && trim((string) ($acct['account_number'] ?? '')) === $incomingAcct;
                });

                if (! $matched) {
                    throw new DomainException('Bank account does not match your verified vendor bank accounts on file. Contact Finance to update payout details.');
                }
            }
        }

        if ($requisition->status !== Requisition::STATUS_PAYMENT_FAILED
            && ! empty($requisition->vendor_account_number)
            && $requisition->vendor_account_number !== $incomingAcct) {
            throw new DomainException('Payout bank details are already locked for this order. Contact Finance to modify them.');
        }
    }

    private function resolvePoLines(Requisition $requisition, ?PurchaseOrder $po): array
    {
        $source = is_array($po?->items) && $po->items !== []
            ? $po->items
            : (is_array($requisition->items) ? $requisition->items : []);

        return array_values(array_map(function ($item, $idx) {
            return [
                'line_id' => (string) ($item['line_id'] ?? ('line_'.$idx)),
                'name' => (string) ($item['name'] ?? 'Item '.($idx + 1)),
                'qty' => (float) ($item['qty'] ?? 0),
                'unit_price' => (float) ($item['unit_price'] ?? $item['price'] ?? 0),
            ];
        }, $source, array_keys($source)));
    }
}
