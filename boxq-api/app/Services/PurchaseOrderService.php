<?php

namespace App\Services;

use App\Mail\PurchaseOrderMail;
use App\Models\AuditLog;
use App\Models\Notification;
use App\Models\Payment;
use App\Models\PurchaseOrder;
use App\Models\Requisition;
use App\Models\User;
use App\Models\Vendor;
use Barryvdh\DomPDF\Facade\Pdf;
use DomainException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Throwable;

class PurchaseOrderService
{
    public function __construct(private readonly DocumentNumberService $numbers) {}

    public function create(Requisition $requisition, Vendor $vendor, User $actor): PurchaseOrder
    {
        if (! in_array($requisition->status, [Requisition::STATUS_APPROVED], true)) {
            throw new DomainException('A purchase order can only be generated for an approved requisition.');
        }

        if (! $vendor->canReceivePurchaseOrder()) {
            throw new DomainException($vendor->isBlocked()
                ? 'This vendor is blocked and cannot receive purchase orders.'
                : 'The selected vendor is inactive or suspended.');
        }

        if (PurchaseOrder::query()
            ->where('requisition_id', (string) $requisition->getKey())
            ->where('status', '!=', PurchaseOrder::STATUS_CANCELLED)
            ->exists()) {
            throw new DomainException('A purchase order already exists for this requisition.');
        }

        $poNumber = $this->numbers->next('purchase_order', 'PO');
        $items = $this->buildLineItems((array) ($requisition->items ?? []));

        $po = new PurchaseOrder([
            'po_number' => $poNumber,
            'version' => 1,
            'requisition_id' => (string) $requisition->getKey(),
            'vendor_id' => (string) $vendor->getKey(),
            'vendor_name' => $vendor->name,
            'vendor_email' => $vendor->email,
            'department' => $requisition->department,
            'currency' => $requisition->currency,
            'status' => PurchaseOrder::STATUS_GENERATED,
            'fulfillment_status' => PurchaseOrder::FULFILLMENT_PENDING,
            'fulfillment_history' => [[
                'status' => PurchaseOrder::FULFILLMENT_PENDING,
                'actor' => $actor->name,
                'notes' => "PO {$poNumber} generated.",
                'timestamp' => now()->toISOString(),
            ]],
            'subtotal' => (float) ($requisition->subtotal ?? $requisition->total_price),
            'tax_amount' => (float) ($requisition->tax_amount ?? 0),
            'total_amount' => (float) $requisition->total_price,
            'payment_terms' => $vendor->payment_terms ?: 'Net 30',
            'items' => $items,
            'amendments' => [],
        ]);

        $this->renderAndStorePdf($po, $requisition, $vendor);
        $po->save();

        // Update matching active contract utilized_spend when applicable
        $activeContract = \App\Models\Contract::query()
            ->where('vendor_id', (string) $vendor->getKey())
            ->where('status', \App\Models\Contract::STATUS_ACTIVE)
            ->first();
        if ($activeContract) {
            $activeContract->utilized_spend = round((float) ($activeContract->utilized_spend ?? 0.0) + (float) $po->total_amount, 2);
            $activeContract->save();
        }

        $requisition->vendor_account_name = $vendor->name;
        $requisition->vendor_email = $vendor->email;
        $requisition->vendor_address = $vendor->address;
        $requisition->vendor_tax_id = $vendor->tax_id;
        $requisition->vendor_payment_terms = $vendor->payment_terms;
        $requisition->po_number = $poNumber;
        $requisition->fulfillment_status = Requisition::FULFILLMENT_PENDING;
        $requisition->fulfillment_history = $po->fulfillment_history;
        $requisition->status = Requisition::STATUS_PO_CREATED;
        $requisition->po_issued_at = now();
        $requisition->save();

        app(WebhookDispatcher::class)->dispatchEvent('po.created', [
            'purchase_order_id' => (string) $po->getKey(),
            'po_number' => $po->po_number,
            'vendor_name' => $vendor->name,
            'total_amount' => (float) $po->total_amount,
            'currency' => (string) $po->currency,
            'summary' => "PO {$po->po_number} created for {$vendor->name} ({$po->currency} {$po->total_amount}).",
        ]);

        return $po;
    }

    public function send(PurchaseOrder $po, User $actor, ?string $ip = null): PurchaseOrder
    {
        if (in_array($po->status, [PurchaseOrder::STATUS_CLOSED, PurchaseOrder::STATUS_CANCELLED], true)) {
            throw new DomainException('Cannot send a closed or cancelled purchase order.');
        }

        $requisition = Requisition::query()->findOrFail($po->requisition_id);
        $vendor = Vendor::query()->find($po->vendor_id)
            ?? Vendor::query()->where('email', $po->vendor_email ?: $requisition->vendor_email)->first();

        if (! $vendor || ! $vendor->email) {
            throw new DomainException('Vendor email is missing for this purchase order.');
        }

        try {
            Mail::to($vendor->email)->queue(new PurchaseOrderMail($po, $requisition, $vendor));
        } catch (Throwable $e) {
            Log::error('Failed to queue PO email to vendor.', [
                'po_number' => $po->po_number,
                'vendor_email' => $vendor->email,
                'error' => $e->getMessage(),
            ]);
        }

        if ($po->status === PurchaseOrder::STATUS_GENERATED) {
            $po->status = PurchaseOrder::STATUS_SENT;
        }
        $po->sent_at = now();
        $po->sent_by = $actor->name;
        $po->save();

        AuditLog::create([
            'requisition_id' => (string) $requisition->getKey(),
            'user_id' => (string) $actor->getKey(),
            'user_name' => $actor->name,
            'ip_address' => $ip,
            'action' => "Sent PO {$po->po_number} (v{$po->version}) to Vendor",
        ]);

        return $po;
    }

    /**
     * Create a new versioned amendment on an active PO and regenerate its PDF.
     *
     * @param  array<string, mixed>  $changes
     */
    public function amend(PurchaseOrder $po, array $changes, User $actor, string $reason, ?string $ip = null): PurchaseOrder
    {
        if (in_array($po->status, [PurchaseOrder::STATUS_CLOSED, PurchaseOrder::STATUS_CANCELLED], true)) {
            throw new DomainException('Closed or cancelled purchase orders cannot be amended.');
        }

        $requisition = Requisition::query()->findOrFail($po->requisition_id);
        $vendor = Vendor::query()->find($po->vendor_id);

        $previousVersion = (int) ($po->version ?? 1);
        $previousTotal = (float) $po->total_amount;
        $previousItems = is_array($po->items) ? $po->items : [];

        $previousReceivedByLineId = [];
        foreach ($previousItems as $idx => $prevItem) {
            $lid = (string) ($prevItem['line_id'] ?? ('line_'.$idx));
            $previousReceivedByLineId[$lid] = (float) ($prevItem['received_qty'] ?? 0);
        }

        $newItems = isset($changes['items']) && is_array($changes['items'])
            ? $this->buildLineItems($changes['items'], $previousReceivedByLineId)
            : $previousItems;

        foreach ($newItems as $nItem) {
            $lid = (string) ($nItem['line_id'] ?? '');
            $received = (float) ($previousReceivedByLineId[$lid] ?? $nItem['received_qty'] ?? 0);
            if ((float) $nItem['qty'] + 0.0001 < $received) {
                throw new DomainException("Cannot reduce quantity of '{$nItem['name']}' below already received quantity ({$received}).");
            }
        }

        $newSubtotal = round((float) collect($newItems)->sum(fn ($i) => (float) $i['qty'] * (float) $i['unit_price']), 2);
        $taxRate = $requisition->has_tax ? (float) config('boxq.tax.rate', 0.11) : 0.0;
        $newTax = round($newSubtotal * $taxRate, 2);
        $newTotal = round($newSubtotal + $newTax, 2);
        $delta = round($newTotal - $previousTotal, 2);

        if ($delta > 0.01) {
            $fxRate = max(1.0, (float) ($requisition->exchange_rate ?: config('boxq.currency.default_idr_rate', 15500)));
            $deltaUsd = strtoupper((string) ($po->currency ?: $requisition->currency ?: 'USD')) === 'IDR'
                ? round($delta / $fxRate, 2)
                : $delta;
            $budgetCheck = app(BudgetService::class)->check((string) $requisition->department, $deltaUsd, $requisition->category);
            if (! empty($budgetCheck['is_hard_blocked'])) {
                throw new DomainException('PO amendment exceeds the remaining department budget.');
            }
        }

        $amendments = is_array($po->amendments) ? $po->amendments : [];
        $amendments[] = [
            'version' => $previousVersion,
            'reason' => strip_tags($reason),
            'previous_total' => $previousTotal,
            'new_total' => $newTotal,
            'delta' => round($newTotal - $previousTotal, 2),
            'previous_pdf_path' => $po->pdf_path,
            'amended_by_id' => (string) $actor->getKey(),
            'amended_by' => $actor->name,
            'created_at' => now()->toISOString(),
        ];

        $po->version = $previousVersion + 1;
        $po->items = $newItems;
        $po->subtotal = $newSubtotal;
        $po->tax_amount = $newTax;
        $po->total_amount = $newTotal;
        if (isset($changes['delivery_date'])) {
            $po->delivery_date = $changes['delivery_date'];
        }
        if (isset($changes['payment_terms'])) {
            $po->payment_terms = strip_tags((string) $changes['payment_terms']);
        }
        if (isset($changes['shipping_address'])) {
            $po->shipping_address = strip_tags((string) $changes['shipping_address']);
        }
        if (isset($changes['terms_and_conditions'])) {
            $po->terms_and_conditions = strip_tags((string) $changes['terms_and_conditions']);
        }
        $po->amendments = $amendments;

        // Require vendor re-acceptance whenever an acknowledged PO is amended.
        if ($po->status === PurchaseOrder::STATUS_ACKNOWLEDGED) {
            $po->status = PurchaseOrder::STATUS_SENT;
            $po->acknowledged_at = null;
            $po->vendor_signature = null;
        }

        $this->renderAndStorePdf($po, $requisition, $vendor);
        $po->save();

        // Sync updated totals & items back to Requisition so payments & budgets remain consistent
        $fxRate = max(1.0, (float) ($requisition->exchange_rate ?: config('boxq.currency.default_idr_rate', 15500)));
        $requisition->items = array_map(fn ($i) => [
            'name' => $i['name'],
            'qty' => $i['qty'],
            'price' => $i['unit_price'],
        ], $newItems);
        $requisition->subtotal = $newSubtotal;
        $requisition->tax_amount = $newTax;
        $requisition->total_price = $newTotal;
        $requisition->total_price_usd = strtoupper((string) ($requisition->currency ?: 'USD')) === 'IDR'
            ? round($newTotal / $fxRate, 2)
            : $newTotal;
        $requisition->save();

        // Re-evaluate any open invoices against the amended PO terms
        $openInvoices = \App\Models\Invoice::query()
            ->where('purchase_order_id', (string) $po->getKey())
            ->whereIn('status', [\App\Models\Invoice::STATUS_SUBMITTED, \App\Models\Invoice::STATUS_APPROVED_FOR_PAYMENT])
            ->get();
        foreach ($openInvoices as $inv) {
            app(InvoiceService::class)->rematch($inv);
        }

        AuditLog::create([
            'requisition_id' => (string) $requisition->getKey(),
            'user_id' => (string) $actor->getKey(),
            'user_name' => $actor->name,
            'ip_address' => $ip,
            'action' => "Amended PO {$po->po_number} to v{$po->version}",
            'changes' => [
                'total_amount' => ['old' => $previousTotal, 'new' => $newTotal],
                'reason' => ['old' => null, 'new' => strip_tags($reason)],
            ],
        ]);

        return $po;
    }

    /**
     * Record vendor portal acceptance & electronic signature proof.
     *
     * @param  array{signer_name: string, signer_title?: ?string, signature_data?: ?string}  $signature
     */
    public function acknowledge(
        PurchaseOrder $po,
        User $vendorUser,
        array $signature,
        ?string $ip = null,
        ?string $userAgent = null
    ): PurchaseOrder {
        $poEmail = (string) ($po->vendor_email ?? '');
        if ($poEmail === '') {
            $req = Requisition::query()->find($po->requisition_id);
            $poEmail = (string) ($req?->vendor_email ?? '');
        }

        if ($poEmail === '' || strcasecmp($poEmail, (string) $vendorUser->email) !== 0) {
            throw new DomainException('You are not authorized to acknowledge this purchase order.');
        }

        if (! in_array($po->status, [PurchaseOrder::STATUS_GENERATED, PurchaseOrder::STATUS_SENT], true)) {
            throw new DomainException('This purchase order is not awaiting vendor acknowledgement.');
        }

        $po->status = PurchaseOrder::STATUS_ACKNOWLEDGED;
        $po->acknowledged_at = now();
        $po->acknowledged_by_vendor_id = (string) $vendorUser->getKey();
        if (in_array($po->fulfillment_status, [null, '', PurchaseOrder::FULFILLMENT_PENDING], true)) {
            $po->fulfillment_status = PurchaseOrder::FULFILLMENT_ACKNOWLEDGED;
        }
        $history = is_array($po->fulfillment_history) ? $po->fulfillment_history : [];
        $history[] = [
            'status' => PurchaseOrder::FULFILLMENT_ACKNOWLEDGED,
            'actor' => $vendorUser->name.' (Vendor)',
            'notes' => 'PO electronically signed and acknowledged.',
            'timestamp' => now()->toISOString(),
        ];
        $po->fulfillment_history = $history;
        $po->vendor_signature = [
            'signer_name' => strip_tags((string) $signature['signer_name']),
            'signer_title' => isset($signature['signer_title']) ? strip_tags((string) $signature['signer_title']) : null,
            'signature_data' => $signature['signature_data'] ?? null,
            'signed_at' => now()->toISOString(),
            'ip_address' => $ip,
            'user_agent' => $userAgent ? substr($userAgent, 0, 255) : null,
            'document_hash_sha256' => $po->document_hash_sha256,
            'po_version' => (int) ($po->version ?? 1),
        ];

        $requisition = Requisition::query()->find($po->requisition_id);
        $vendor = Vendor::query()->find($po->vendor_id);
        if ($requisition) {
            $this->renderAndStorePdf($po, $requisition, $vendor);
        }

        $po->save();

        if ($requisition) {
            $requisition->fulfillment_status = $po->fulfillment_status;
            $requisition->fulfillment_history = $po->fulfillment_history;
            $requisition->save();

            AuditLog::create([
                'requisition_id' => (string) $requisition->getKey(),
                'user_id' => (string) $vendorUser->getKey(),
                'user_name' => $vendorUser->name.' (Vendor)',
                'ip_address' => $ip,
                'action' => "Vendor E-Signed & Acknowledged PO {$po->po_number} (v{$po->version})",
            ]);

            foreach (User::query()->whereIn('role', [User::ROLE_FINANCE, User::ROLE_ADMIN])->where('is_active', '!=', false)->get() as $staff) {
                Notification::create([
                    'user_id' => (string) $staff->getKey(),
                    'title' => "PO Acknowledged: {$po->po_number}",
                    'message' => "{$po->vendor_name} e-signed and accepted {$po->po_number} (v{$po->version}).",
                    'type' => 'success',
                    'link' => '/purchase-orders',
                    'is_read' => false,
                ]);
            }
        }

        return $po;
    }

    /**
     * Update shipment / fulfillment status on a PO and sync to its linked Requisition.
     *
     * @param  array<string, mixed>  $payload
     */
    public function updateFulfillment(
        PurchaseOrder $po,
        User $actor,
        array $payload,
        ?string $ip = null
    ): PurchaseOrder {
        if ($actor->isVendor()) {
            $poEmail = (string) ($po->vendor_email ?? '');
            if ($poEmail === '') {
                $req = Requisition::query()->find($po->requisition_id);
                $poEmail = (string) ($req?->vendor_email ?? '');
            }
            if ($poEmail === '' || strcasecmp($poEmail, (string) $actor->email) !== 0) {
                throw new DomainException('You are not authorized to update fulfillment for this purchase order.');
            }
        }

        if (in_array($po->status, [PurchaseOrder::STATUS_CLOSED, PurchaseOrder::STATUS_CANCELLED], true)) {
            throw new DomainException('Fulfillment cannot be updated for a closed or cancelled purchase order.');
        }

        $targetStatus = (string) ($payload['fulfillment_status'] ?? '');
        $allowedTargets = $actor->isVendor()
            ? [PurchaseOrder::FULFILLMENT_PREPARING, PurchaseOrder::FULFILLMENT_SHIPPED]
            : [
                PurchaseOrder::FULFILLMENT_PENDING,
                PurchaseOrder::FULFILLMENT_ACKNOWLEDGED,
                PurchaseOrder::FULFILLMENT_PREPARING,
                PurchaseOrder::FULFILLMENT_SHIPPED,
                PurchaseOrder::FULFILLMENT_PARTIALLY_DELIVERED,
                PurchaseOrder::FULFILLMENT_DELIVERED,
            ];

        if (! in_array($targetStatus, $allowedTargets, true)) {
            throw new DomainException("Invalid fulfillment status transition to '{$targetStatus}'.");
        }

        $carrier = isset($payload['shipping_carrier']) ? trim(strip_tags((string) $payload['shipping_carrier'])) : (string) ($po->shipping_carrier ?? '');
        $tracking = isset($payload['tracking_number']) ? trim(strip_tags((string) $payload['tracking_number'])) : (string) ($po->tracking_number ?? '');

        if ($targetStatus === PurchaseOrder::FULFILLMENT_SHIPPED && ($carrier === '' || $tracking === '')) {
            throw new DomainException('Shipping carrier and tracking number are required when marking an order as Shipped.');
        }

        $previousStatus = (string) ($po->fulfillment_status ?: PurchaseOrder::FULFILLMENT_PENDING);
        $notes = isset($payload['fulfillment_notes']) ? trim(strip_tags((string) $payload['fulfillment_notes'])) : null;
        $eta = isset($payload['expected_delivery_date']) && $payload['expected_delivery_date'] !== ''
            ? (string) $payload['expected_delivery_date']
            : $po->expected_delivery_date;

        $po->fulfillment_status = $targetStatus;
        if ($carrier !== '') {
            $po->shipping_carrier = $carrier;
        }
        if ($tracking !== '') {
            $po->tracking_number = $tracking;
        }
        if ($eta) {
            $po->expected_delivery_date = $eta;
        }
        if ($notes !== null && $notes !== '') {
            $po->fulfillment_notes = $notes;
        }
        if ($targetStatus === PurchaseOrder::FULFILLMENT_SHIPPED && ! $po->shipped_at) {
            $po->shipped_at = now();
        }
        if ($targetStatus === PurchaseOrder::FULFILLMENT_DELIVERED && ! $po->delivered_at) {
            $po->delivered_at = now();
        }

        $actorLabel = $actor->isVendor() ? $actor->name.' (Vendor)' : $actor->name;
        $history = is_array($po->fulfillment_history) ? $po->fulfillment_history : [];
        $history[] = [
            'status' => $targetStatus,
            'actor' => $actorLabel,
            'carrier' => $carrier !== '' ? $carrier : null,
            'tracking_number' => $tracking !== '' ? $tracking : null,
            'expected_delivery_date' => $eta ?: null,
            'notes' => $notes ?: null,
            'timestamp' => now()->toISOString(),
        ];
        $po->fulfillment_history = $history;
        $po->save();

        $requisition = Requisition::query()->find($po->requisition_id);
        if ($requisition) {
            $requisition->po_number = $po->po_number;
            $requisition->fulfillment_status = $po->fulfillment_status;
            $requisition->shipping_carrier = $po->shipping_carrier;
            $requisition->tracking_number = $po->tracking_number;
            $requisition->expected_delivery_date = $po->expected_delivery_date;
            $requisition->shipped_at = $po->shipped_at;
            $requisition->delivered_at = $po->delivered_at;
            $requisition->fulfillment_notes = $po->fulfillment_notes;
            $requisition->fulfillment_history = $po->fulfillment_history;
            $requisition->save();

            AuditLog::create([
                'requisition_id' => (string) $requisition->getKey(),
                'user_id' => (string) $actor->getKey(),
                'user_name' => $actorLabel,
                'ip_address' => $ip,
                'action' => "Fulfillment Updated: {$targetStatus} ({$po->po_number})",
                'changes' => [
                    'fulfillment_status' => ['old' => $previousStatus, 'new' => $targetStatus],
                    'tracking_number' => ['old' => null, 'new' => $tracking ?: null],
                ],
            ]);

            $trackingSuffix = $tracking !== '' ? " ({$carrier}: {$tracking})" : '';
            Notification::create([
                'user_id' => (string) $requisition->user_id,
                'title' => "Order {$targetStatus}: {$po->po_number}",
                'message' => "{$actorLabel} updated fulfillment to {$targetStatus}{$trackingSuffix}.",
                'type' => $targetStatus === PurchaseOrder::FULFILLMENT_SHIPPED ? 'success' : 'info',
                'link' => '/requisition/'.$requisition->getKey(),
                'is_read' => false,
            ]);
        }

        return $po;
    }

    public function close(PurchaseOrder $po, User $actor, ?string $ip = null): PurchaseOrder
    {
        if (! $po->canTransitionTo(PurchaseOrder::STATUS_CLOSED)) {
            throw new DomainException("Cannot close purchase order from status '{$po->status}'.");
        }

        $po->status = PurchaseOrder::STATUS_CLOSED;
        $po->closed_at = now();
        $po->closed_by = $actor->name;
        $po->save();

        AuditLog::create([
            'requisition_id' => (string) $po->requisition_id,
            'user_id' => (string) $actor->getKey(),
            'user_name' => $actor->name,
            'ip_address' => $ip,
            'action' => "Closed PO {$po->po_number}",
        ]);

        return $po;
    }

    public function cancel(PurchaseOrder $po, User $actor, string $reason, ?string $ip = null): PurchaseOrder
    {
        if (! $po->canTransitionTo(PurchaseOrder::STATUS_CANCELLED)) {
            throw new DomainException("Cannot cancel purchase order from status '{$po->status}'.");
        }

        $hasBlockingPayment = Payment::query()
            ->where('requisition_id', (string) $po->requisition_id)
            ->whereIn('status', [
                Payment::STATUS_SCHEDULED,
                Payment::STATUS_PENDING,
                Payment::STATUS_PROCESSING,
                Payment::STATUS_COMPLETED,
                Payment::STATUS_RECONCILED,
            ])
            ->exists();

        if ($hasBlockingPayment) {
            throw new DomainException('Cannot cancel a purchase order that has scheduled, processing, or completed payments.');
        }

        $hasActiveInvoice = \App\Models\Invoice::query()
            ->where('purchase_order_id', (string) $po->getKey())
            ->where('status', '!=', \App\Models\Invoice::STATUS_DISPUTED)
            ->exists();

        if ($hasActiveInvoice) {
            throw new DomainException('Cannot cancel a purchase order with active invoices on file.');
        }

        $hasReceipts = \App\Models\GoodsReceipt::query()
            ->where('purchase_order_id', (string) $po->getKey())
            ->exists();

        if ($hasReceipts) {
            throw new DomainException('Cannot cancel a purchase order that already has goods receipts recorded.');
        }

        $po->status = PurchaseOrder::STATUS_CANCELLED;
        $po->cancelled_at = now();
        $po->cancelled_by = $actor->name;
        $po->cancel_reason = strip_tags($reason);
        $po->save();

        // Revert linked requisition back to Approved so Finance can issue a replacement PO
        if ($requisition = Requisition::query()->find($po->requisition_id)) {
            if ($requisition->status === Requisition::STATUS_PO_CREATED) {
                $requisition->status = Requisition::STATUS_APPROVED;
                $requisition->po_issued_at = null;
                $requisition->po_number = null;
                $requisition->fulfillment_status = null;
                $requisition->save();
            }
        }

        AuditLog::create([
            'requisition_id' => (string) $po->requisition_id,
            'user_id' => (string) $actor->getKey(),
            'user_name' => $actor->name,
            'ip_address' => $ip,
            'action' => "Cancelled PO {$po->po_number}",
            'changes' => [
                'cancel_reason' => ['old' => null, 'new' => $po->cancel_reason],
            ],
        ]);

        return $po;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rawItems
     * @param  array<string, float>  $preservedReceivedByLineId
     * @return array<int, array<string, mixed>>
     */
    private function buildLineItems(array $rawItems, array $preservedReceivedByLineId = []): array
    {
        return array_values(array_map(function (array $item, int $idx) use ($preservedReceivedByLineId): array {
            $qty = (float) ($item['qty'] ?? 1);
            $unitPrice = (float) ($item['unit_price'] ?? $item['price'] ?? 0);
            $lineId = (string) ($item['line_id'] ?? ('line_'.$idx));
            $received = array_key_exists('received_qty', $item)
                ? (float) $item['received_qty']
                : (float) ($preservedReceivedByLineId[$lineId] ?? 0.0);

            return [
                'line_id' => $lineId,
                'name' => strip_tags((string) ($item['name'] ?? 'Item '.($idx + 1))),
                'qty' => $qty,
                'price' => $unitPrice,
                'unit_price' => $unitPrice,
                'line_total' => round($qty * $unitPrice, 2),
                'received_qty' => $received,
            ];
        }, $rawItems, array_keys($rawItems)));
    }

    private function renderAndStorePdf(PurchaseOrder $po, Requisition $requisition, ?Vendor $vendor): void
    {
        $pdf = Pdf::loadView('pdf.po', [
            'requisition' => $requisition,
            'po' => $po,
            'vendor' => (object) [
                'name' => $vendor?->name ?? $po->vendor_name ?? 'N/A',
                'address' => $vendor?->address ?? $requisition->vendor_address ?? 'N/A',
                'email' => $vendor?->email ?? $po->vendor_email ?? 'N/A',
                'tax_id' => $vendor?->tax_id ?? $requisition->vendor_tax_id ?? 'N/A',
                'payment_terms' => $po->payment_terms ?? $vendor?->payment_terms ?? 'N/A',
            ],
        ]);

        $output = $pdf->output();
        $version = (int) ($po->version ?? 1);
        $path = 'pos/'.$po->po_number.($version > 1 ? '-v'.$version : '').'.pdf';
        Storage::disk(config('boxq.attachments.disk'))->put($path, $output);

        $po->pdf_path = $path;
        $po->document_hash_sha256 = hash('sha256', $output);
    }
}
