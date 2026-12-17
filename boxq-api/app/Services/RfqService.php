<?php

namespace App\Services;

use App\Models\Notification;
use App\Models\Requisition;
use App\Models\Rfq;
use App\Models\RfqQuote;
use App\Models\SavingsRecord;
use App\Models\User;
use App\Models\Vendor;
use DomainException;

class RfqService
{
    public function __construct(
        private readonly DocumentNumberService $numbers,
        private readonly RfqComparisonEvaluator $comparator,
        private readonly RequisitionCalculator $calculator,
        private readonly PurchaseOrderService $purchaseOrders
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(User $actor, array $data): Rfq
    {
        $items = array_values(array_map(function (array $item, int $idx): array {
            return [
                'line_id' => (string) ($item['line_id'] ?? ('line_'.$idx)),
                'name' => strip_tags((string) $item['name']),
                'specs' => isset($item['specs']) ? strip_tags((string) $item['specs']) : null,
                'qty' => (float) $item['qty'],
                'unit' => (string) ($item['unit'] ?? 'unit'),
                'baseline_unit_price' => (float) ($item['baseline_unit_price'] ?? 0),
            ];
        }, (array) $data['items'], array_keys((array) $data['items'])));

        return Rfq::create([
            'rfq_number' => $this->numbers->next('rfq', 'RFQ'),
            'title' => strip_tags((string) $data['title']),
            'description' => isset($data['description']) ? strip_tags((string) $data['description']) : null,
            'department' => (string) ($data['department'] ?? $actor->department),
            'category' => (string) ($data['category'] ?? 'General'),
            'currency' => (string) ($data['currency'] ?? 'USD'),
            'requester_id' => (string) $actor->getKey(),
            'requester_name' => $actor->name,
            'status' => Rfq::STATUS_DRAFT,
            'submission_deadline' => $data['submission_deadline'] ?? now()->addDays(7)->toDateString(),
            'items' => $items,
            'invited_vendor_ids' => array_values((array) ($data['invited_vendor_ids'] ?? [])),
        ]);
    }

    public function publish(Rfq $rfq, User $actor): Rfq
    {
        if ($rfq->status !== Rfq::STATUS_DRAFT) {
            throw new DomainException('Only draft RFQs can be published.');
        }

        $vendorIds = (array) ($rfq->invited_vendor_ids ?? []);
        if ($vendorIds === []) {
            throw new DomainException('Invite at least one vendor before publishing an RFQ.');
        }

        $vendors = Vendor::query()->whereIn('_id', $vendorIds)->get();
        $invitedCount = 0;

        foreach ($vendors as $vendor) {
            if (! $vendor->canReceivePurchaseOrder()) {
                continue;
            }
            $invitedCount++;

            RfqQuote::updateOrCreate(
                ['rfq_id' => (string) $rfq->getKey(), 'vendor_id' => (string) $vendor->getKey()],
                [
                    'vendor_name' => $vendor->name,
                    'vendor_email' => $vendor->email,
                    'status' => RfqQuote::STATUS_INVITED,
                ]
            );

            if ($vendor->email) {
                $portalUser = User::query()
                    ->where('role', User::ROLE_VENDOR)
                    ->where('email', 'regexp', '/^'.preg_quote((string) $vendor->email, '/').'$/i')
                    ->first();

                if ($portalUser) {
                    Notification::create([
                        'user_id' => (string) $portalUser->getKey(),
                        'title' => "New Quote Request: {$rfq->rfq_number}",
                        'message' => "You have been invited to submit a quote for '{$rfq->title}'.",
                        'type' => 'info',
                        'link' => '/vendor/dashboard',
                        'is_read' => false,
                    ]);
                }
            }
        }

        if ($invitedCount === 0) {
            throw new DomainException('None of the selected vendors are eligible to receive quotes. Choose at least one active, approved vendor.');
        }

        $rfq->status = Rfq::STATUS_OPEN;
        $rfq->published_at = now();
        $rfq->save();

        return $rfq;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function submitQuote(Rfq $rfq, Vendor $vendor, array $data): RfqQuote
    {
        if (! in_array($rfq->status, [Rfq::STATUS_OPEN, Rfq::STATUS_EVALUATING], true)) {
            throw new DomainException('This RFQ is not currently accepting quotes.');
        }

        if (! $vendor->canReceivePurchaseOrder()) {
            throw new DomainException('Blocked, suspended, or non-compliant vendors cannot submit quotes.');
        }

        $invitedIds = array_map('strval', (array) ($rfq->invited_vendor_ids ?? []));
        if ($invitedIds !== [] && ! in_array((string) $vendor->getKey(), $invitedIds, true)) {
            throw new DomainException('This vendor was not invited to quote on this RFQ.');
        }

        if ($rfq->submission_deadline && now()->startOfDay()->gt($rfq->submission_deadline->copy()->endOfDay())) {
            throw new DomainException('The submission deadline for this RFQ has passed.');
        }

        $items = array_values(array_map(function (array $item, int $idx): array {
            $qty = (float) ($item['qty'] ?? 1);
            $unitPrice = (float) ($item['unit_price'] ?? 0);

            return [
                'rfq_line_id' => (string) ($item['rfq_line_id'] ?? ('line_'.$idx)),
                'name' => strip_tags((string) ($item['name'] ?? 'Item '.($idx + 1))),
                'qty' => $qty,
                'unit_price' => $unitPrice,
                'line_total' => round($qty * $unitPrice, 2),
            ];
        }, (array) $data['items'], array_keys((array) $data['items'])));

        $total = round((float) collect($items)->sum('line_total'), 2);

        $quote = RfqQuote::updateOrCreate(
            ['rfq_id' => (string) $rfq->getKey(), 'vendor_id' => (string) $vendor->getKey()],
            [
                'vendor_name' => $vendor->name,
                'vendor_email' => $vendor->email,
                'status' => RfqQuote::STATUS_SUBMITTED,
                'submitted_at' => now(),
                'valid_until' => $data['valid_until'] ?? now()->addDays(30)->toDateString(),
                'lead_time_days' => (int) ($data['lead_time_days'] ?? 7),
                'payment_terms' => strip_tags((string) ($data['payment_terms'] ?? $vendor->payment_terms ?? 'Net 30')),
                'notes' => isset($data['notes']) ? strip_tags((string) $data['notes']) : null,
                'items' => $items,
                'total_amount' => $total,
            ]
        );

        if ($rfq->status === Rfq::STATUS_OPEN) {
            $rfq->status = Rfq::STATUS_EVALUATING;
            $rfq->save();
        }

        return $quote;
    }

    /**
     * @return array<string, mixed>
     */
    public function compare(Rfq $rfq): array
    {
        $quotes = RfqQuote::query()
            ->where('rfq_id', (string) $rfq->getKey())
            ->whereIn('status', [RfqQuote::STATUS_SUBMITTED, RfqQuote::STATUS_SHORTLISTED, RfqQuote::STATUS_AWARDED])
            ->get();

        $vendorScores = Vendor::query()
            ->whereIn('_id', $quotes->pluck('vendor_id')->filter()->values()->all())
            ->get()
            ->keyBy(fn (Vendor $v) => (string) $v->getKey());

        $payload = $quotes->map(function (RfqQuote $q) use ($vendorScores) {
            $vendor = $vendorScores->get((string) $q->vendor_id);
            $quality = (float) ($vendor?->scorecard_summary['overall_score'] ?? 85.0);

            return [
                'id' => (string) $q->getKey(),
                'vendor_id' => (string) $q->vendor_id,
                'vendor_name' => $q->vendor_name,
                'status' => $q->status,
                'total_amount' => (float) $q->total_amount,
                'lead_time_days' => (int) ($q->lead_time_days ?? 14),
                'payment_terms' => $q->payment_terms,
                'vendor_quality_score' => $quality,
                'items' => (array) ($q->items ?? []),
            ];
        })->values()->all();

        return $this->comparator->compare((array) ($rfq->items ?? []), $payload);
    }

    /**
     * Award a winning quote and convert it directly into a Requisition (and optionally a PO) + SavingsRecord.
     *
     * @return array<string, mixed>
     */
    public function award(Rfq $rfq, RfqQuote $quote, User $actor, bool $createPo = false): array
    {
        if ($rfq->status === Rfq::STATUS_AWARDED) {
            throw new DomainException('This RFQ has already been awarded.');
        }

        if ((string) $quote->rfq_id !== (string) $rfq->getKey()) {
            throw new DomainException('Quote does not belong to this RFQ.');
        }

        if (! in_array($quote->status, [RfqQuote::STATUS_SUBMITTED, RfqQuote::STATUS_SHORTLISTED], true)) {
            throw new DomainException('Only submitted quotes can be awarded.');
        }

        if ($createPo && ! $actor->isAdmin() && ! $actor->isFinance()) {
            throw new DomainException('Only Finance or Admin can award directly into a Purchase Order.');
        }

        $vendor = Vendor::query()->findOrFail($quote->vendor_id);
        if (! $vendor->canReceivePurchaseOrder()) {
            throw new DomainException('Cannot award RFQ to a blocked or inactive vendor.');
        }

        $comparison = $this->compare($rfq);

        $reqItems = array_map(fn ($item) => [
            'name' => $item['name'],
            'qty' => max(0.01, round((float) $item['qty'], 4)),
            'price' => (float) $item['unit_price'],
        ], (array) ($quote->items ?? []));

        $calc = $this->calculator->calculate($reqItems, true, $rfq->currency ?: 'USD');

        if ($createPo) {
            $budgetCheck = app(BudgetService::class)->check((string) $rfq->department, (float) $calc['total_price_usd'], $rfq->category);
            if (! empty($budgetCheck['is_hard_blocked'])) {
                throw new DomainException('Award exceeds the remaining department budget and cannot bypass approval.');
            }
        }

        RfqQuote::query()
            ->where('rfq_id', (string) $rfq->getKey())
            ->where('_id', '!=', $quote->getKey())
            ->update(['status' => RfqQuote::STATUS_REJECTED]);

        $quote->status = RfqQuote::STATUS_AWARDED;
        $quote->save();

        $requisition = Requisition::create([
            'user_id' => (string) $actor->getKey(),
            'requester' => $actor->name,
            'department' => $rfq->department,
            'category' => $rfq->category,
            'justification' => "Awarded from {$rfq->rfq_number}: {$rfq->title} (Winning vendor: {$vendor->name})",
            'items' => $reqItems,
            'subtotal' => $calc['subtotal'],
            'has_tax' => true,
            'tax_amount' => $calc['tax_amount'],
            'total_price' => $calc['total_price'],
            'total_price_usd' => $calc['total_price_usd'],
            'currency' => $rfq->currency ?: 'USD',
            'exchange_rate' => $calc['exchange_rate'],
            'cost_centers' => [['department' => $rfq->department, 'percentage' => 100]],
            'status' => $createPo ? Requisition::STATUS_APPROVED : Requisition::STATUS_DRAFT,
            'approval_stage' => $createPo ? 'Completed' : null,
            'approved_at' => $createPo ? now() : null,
            'vendor_account_name' => $vendor->name,
            'vendor_email' => $vendor->email,
            'vendor_address' => $vendor->address,
            'vendor_tax_id' => $vendor->tax_id,
            'vendor_payment_terms' => $quote->payment_terms ?: $vendor->payment_terms,
            'amount_paid' => 0,
        ]);

        $po = null;
        if ($createPo && ($actor->isAdmin() || $actor->isFinance())) {
            app(BudgetService::class)->reserve($requisition, $actor);
            $po = $this->purchaseOrders->create($requisition, $vendor, $actor);
        }

        // Record savings vs baseline (or vs average quote if no baseline set)
        $baselineLocal = $rfq->baselineTotal() > 0 ? $rfq->baselineTotal() : (float) ($comparison['average_quote_total'] ?? $quote->total_amount);
        $rate = max((float) $calc['exchange_rate'], 1.0);
        $toUsd = fn (float $v) => ($rfq->currency === 'IDR') ? round($v / $rate, 2) : round($v, 2);

        $baselineUsd = $toUsd($baselineLocal);
        $negotiatedUsd = $toUsd((float) $quote->total_amount);

        $savings = SavingsRecord::create([
            'rfq_id' => (string) $rfq->getKey(),
            'requisition_id' => (string) $requisition->getKey(),
            'purchase_order_id' => $po ? (string) $po->getKey() : null,
            'vendor_id' => (string) $vendor->getKey(),
            'vendor_name' => $vendor->name,
            'department' => $rfq->department,
            'category' => $rfq->category,
            'currency' => $rfq->currency ?: 'USD',
            'source_type' => 'rfq_award',
            'baseline_amount_usd' => $baselineUsd,
            'negotiated_amount_usd' => $negotiatedUsd,
            'actual_paid_usd' => null,
            'negotiated_savings_usd' => round(max(0.0, $baselineUsd - $negotiatedUsd), 2),
            'realized_savings_usd' => 0.0,
            'recorded_at' => now(),
        ]);

        $rfq->status = Rfq::STATUS_AWARDED;
        $rfq->awarded_quote_id = (string) $quote->getKey();
        $rfq->awarded_vendor_id = (string) $vendor->getKey();
        $rfq->converted_requisition_id = (string) $requisition->getKey();
        $rfq->converted_po_id = $po ? (string) $po->getKey() : null;
        $rfq->awarded_at = now();
        $rfq->save();

        return [
            'rfq' => $rfq,
            'quote' => $quote,
            'requisition' => $requisition,
            'purchase_order' => $po,
            'savings' => $savings,
        ];
    }
}
