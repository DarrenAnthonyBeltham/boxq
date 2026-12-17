<?php

namespace App\Services;

use App\Models\GoodsReceipt;
use App\Models\Notification;
use App\Models\PurchaseOrder;
use App\Models\Requisition;
use App\Models\User;
use DomainException;

class GoodsReceiptService
{
    public function __construct(private readonly DocumentNumberService $numbers) {}

    /**
     * Build normalized PO/Requisition line summary with cumulative received/rejected/damaged/remaining quantities.
     *
     * @return array<int, array<string, mixed>>
     */
    public function lineReceiptSummary(Requisition $requisition, ?PurchaseOrder $po = null): array
    {
        $sourceItems = is_array($po?->items) && $po->items !== []
            ? $po->items
            : (is_array($requisition->items) ? $requisition->items : []);

        $existingQuery = GoodsReceipt::query()
            ->where('requisition_id', (string) $requisition->getKey());
        if ($po) {
            $existingQuery->where(function ($q) use ($po) {
                $q->where('purchase_order_id', (string) $po->getKey())
                    ->orWhereNull('purchase_order_id');
            });
        }
        $existingReceipts = $existingQuery->get();

        $acceptedByLine = [];
        $rejectedByLine = [];
        $damagedByLine = [];

        foreach ($existingReceipts as $grn) {
            foreach ((array) ($grn->items ?? []) as $item) {
                $key = (string) ($item['line_id'] ?? $this->normName((string) ($item['name'] ?? '')));
                $acceptedByLine[$key] = ($acceptedByLine[$key] ?? 0.0) + (float) ($item['accepted_qty'] ?? $item['received_qty'] ?? 0);
                $rejectedByLine[$key] = ($rejectedByLine[$key] ?? 0.0) + (float) ($item['rejected_qty'] ?? 0);
                $damagedByLine[$key] = ($damagedByLine[$key] ?? 0.0) + (float) ($item['damaged_qty'] ?? 0);
            }
        }

        $summary = [];
        foreach ($sourceItems as $idx => $item) {
            $lineId = (string) ($item['line_id'] ?? ('line_'.$idx));
            $name = (string) ($item['name'] ?? 'Item '.($idx + 1));
            $ordered = (float) ($item['qty'] ?? 0);
            $nameKey = $this->normName($name);

            $accepted = (float) ($acceptedByLine[$lineId] ?? $acceptedByLine[$nameKey] ?? 0.0);
            $rejected = (float) ($rejectedByLine[$lineId] ?? $rejectedByLine[$nameKey] ?? 0.0);
            $damaged = (float) ($damagedByLine[$lineId] ?? $damagedByLine[$nameKey] ?? 0.0);

            $summary[] = [
                'line_id' => $lineId,
                'name' => $name,
                'unit_price' => (float) ($item['unit_price'] ?? $item['price'] ?? 0),
                'ordered_qty' => $ordered,
                'accepted_qty' => $accepted,
                'rejected_qty' => $rejected,
                'damaged_qty' => $damaged,
                'remaining_qty' => max(0.0, round($ordered - $accepted, 4)),
            ];
        }

        return $summary;
    }

    /**
     * Map of line_id and normalized item name -> cumulative accepted GRN quantity.
     *
     * @return array<string, float>
     */
    public function acceptedQuantitiesMap(Requisition $requisition, ?PurchaseOrder $po = null): array
    {
        $map = [];
        foreach ($this->lineReceiptSummary($requisition, $po) as $line) {
            $map[$line['line_id']] = (float) $line['accepted_qty'];
            $map[$this->normName((string) $line['name'])] = (float) $line['accepted_qty'];
        }

        return $map;
    }

    /**
     * Create a new Goods Receipt Note (supports partial/multi-GRN and legacy full receipt).
     *
     * @param  array<string, mixed>  $payload
     */
    public function create(Requisition $requisition, User $actor, array $payload): GoodsReceipt
    {
        if (! in_array($requisition->status, [
            Requisition::STATUS_PO_CREATED,
            Requisition::STATUS_RECEIVED,
        ], true)) {
            throw new DomainException('Goods can only be received after a purchase order is created.');
        }

        $po = PurchaseOrder::query()
            ->where('requisition_id', (string) $requisition->getKey())
            ->where('status', '!=', PurchaseOrder::STATUS_CANCELLED)
            ->orderBy('created_at', 'desc')
            ->first();
        $summary = $this->lineReceiptSummary($requisition, $po);
        $summaryById = collect($summary)->keyBy('line_id');
        $summaryByName = collect($summary)->keyBy(fn ($l) => $this->normName((string) $l['name']));

        $inputItems = isset($payload['items']) && is_array($payload['items']) && $payload['items'] !== []
            ? $payload['items']
            : null;

        $receiptLines = [];
        $hasDiscrepancy = false;

        if ($inputItems === null) {
            // Legacy one-click receive: receive all remaining quantities cleanly.
            foreach ($summary as $line) {
                if ($line['remaining_qty'] <= 0) {
                    continue;
                }
                $receiptLines[] = [
                    'line_id' => $line['line_id'],
                    'name' => $line['name'],
                    'ordered_qty' => $line['ordered_qty'],
                    'previously_received_qty' => $line['accepted_qty'],
                    'received_qty' => $line['remaining_qty'],
                    'accepted_qty' => $line['remaining_qty'],
                    'rejected_qty' => 0.0,
                    'damaged_qty' => 0.0,
                    'rejection_reason' => null,
                ];
            }

            if ($receiptLines === []) {
                throw new DomainException('All ordered quantities have already been fully received.');
            }
        } else {
            $batchAcceptedByLine = [];
            foreach ($inputItems as $idx => $row) {
                $lineId = (string) ($row['line_id'] ?? ('line_'.$idx));
                $name = (string) ($row['name'] ?? '');
                $ref = $summaryById->get($lineId) ?? $summaryByName->get($this->normName($name));

                if (! $ref) {
                    throw new DomainException("Unknown PO line item: {$lineId}");
                }

                $received = max(0.0, (float) ($row['received_qty'] ?? 0));
                $rejected = max(0.0, (float) ($row['rejected_qty'] ?? 0));
                $damaged = max(0.0, (float) ($row['damaged_qty'] ?? 0));

                if ($received === 0.0 && $rejected === 0.0 && $damaged === 0.0) {
                    continue;
                }

                if (($rejected + $damaged) > $received) {
                    throw new DomainException("Rejected + damaged quantity cannot exceed received quantity for {$ref['name']}.");
                }

                $accepted = round($received - $rejected - $damaged, 4);
                $canonicalLineId = (string) $ref['line_id'];
                $alreadyInBatch = $batchAcceptedByLine[$canonicalLineId] ?? 0.0;
                $effectiveRemaining = max(0.0, round((float) $ref['remaining_qty'] - $alreadyInBatch, 4));

                if ($accepted > $effectiveRemaining + 0.0001) {
                    throw new DomainException("Accepted quantity ({$accepted}) exceeds remaining open quantity ({$effectiveRemaining}) for {$ref['name']}.");
                }

                $batchAcceptedByLine[$canonicalLineId] = round($alreadyInBatch + $accepted, 4);

                if ($rejected > 0 || $damaged > 0) {
                    $hasDiscrepancy = true;
                }

                $receiptLines[] = [
                    'line_id' => $ref['line_id'],
                    'name' => $ref['name'],
                    'ordered_qty' => $ref['ordered_qty'],
                    'previously_received_qty' => $ref['accepted_qty'],
                    'received_qty' => $received,
                    'accepted_qty' => $accepted,
                    'rejected_qty' => $rejected,
                    'damaged_qty' => $damaged,
                    'rejection_reason' => isset($row['rejection_reason']) ? strip_tags((string) $row['rejection_reason']) : null,
                ];
            }

            if ($receiptLines === []) {
                throw new DomainException('Please enter received quantities for at least one line item.');
            }
        }

        $notes = strip_tags((string) ($payload['delivery_notes'] ?? $payload['notes'] ?? ''));

        $receipt = GoodsReceipt::create([
            'grn_number' => $this->numbers->next('goods_receipt', 'GRN'),
            'purchase_order_id' => $po ? (string) $po->getKey() : null,
            'requisition_id' => (string) $requisition->getKey(),
            'vendor_id' => $po?->vendor_id ? (string) $po->vendor_id : null,
            'received_by_id' => (string) $actor->getKey(),
            'received_by' => $actor->name,
            'received_at' => now(),
            'warehouse_location' => isset($payload['warehouse_location']) ? strip_tags((string) $payload['warehouse_location']) : null,
            'delivery_note_number' => isset($payload['delivery_note_number']) ? strip_tags((string) $payload['delivery_note_number']) : null,
            'notes' => $notes ?: null,
            'status' => GoodsReceipt::STATUS_PARTIAL,
            'items' => $receiptLines,
        ]);

        // Recompute overall completion across all GRNs
        $updatedSummary = $this->lineReceiptSummary($requisition, $po);
        $totalAccepted = (float) collect($updatedSummary)->sum('accepted_qty');
        $allComplete = $totalAccepted > 0 && collect($updatedSummary)->every(fn ($l) => $l['remaining_qty'] <= 0.0001);

        $receipt->status = $hasDiscrepancy
            ? GoodsReceipt::STATUS_DISCREPANCY
            : ($allComplete ? GoodsReceipt::STATUS_COMPLETE : GoodsReceipt::STATUS_PARTIAL);
        $receipt->save();

        $nextFulfillment = $allComplete
            ? PurchaseOrder::FULFILLMENT_DELIVERED
            : ($totalAccepted > 0 ? PurchaseOrder::FULFILLMENT_PARTIALLY_DELIVERED : null);

        $grnHistoryEntry = $nextFulfillment ? [
            'status' => $nextFulfillment,
            'actor' => $actor->name,
            'notes' => "GRN {$receipt->grn_number} recorded ({$receipt->status}).",
            'timestamp' => now()->toISOString(),
        ] : null;

        if ($po) {
            $poItems = is_array($po->items) ? $po->items : [];
            $acceptedLookup = collect($updatedSummary)->keyBy('line_id');
            foreach ($poItems as $idx => $pItem) {
                $lid = (string) ($pItem['line_id'] ?? ('line_'.$idx));
                if ($acceptedLookup->has($lid)) {
                    $poItems[$idx]['received_qty'] = $acceptedLookup->get($lid)['accepted_qty'];
                }
            }
            $po->items = $poItems;
            if ($allComplete) {
                $po->status = PurchaseOrder::STATUS_RECEIVED;
                $po->delivered_at = now();
            } elseif ($totalAccepted > 0) {
                $po->status = PurchaseOrder::STATUS_PARTIALLY_RECEIVED;
            }
            if ($nextFulfillment) {
                $po->fulfillment_status = $nextFulfillment;
                $history = is_array($po->fulfillment_history) ? $po->fulfillment_history : [];
                $history[] = $grnHistoryEntry;
                $po->fulfillment_history = $history;
            }
            $po->save();
        }

        if ($allComplete) {
            $requisition->status = Requisition::STATUS_RECEIVED;
            $requisition->received_at = now();
            $requisition->delivered_at = now();
        }
        if ($nextFulfillment) {
            $requisition->fulfillment_status = $nextFulfillment;
            $reqHistory = is_array($requisition->fulfillment_history) ? $requisition->fulfillment_history : [];
            $reqHistory[] = $grnHistoryEntry;
            $requisition->fulfillment_history = $reqHistory;
        }
        if ($notes !== '') {
            $requisition->reason = $notes;
        }
        $requisition->save();

        $this->notifyStakeholders($requisition, $receipt, $allComplete, $hasDiscrepancy);

        return $receipt;
    }

    private function notifyStakeholders(Requisition $requisition, GoodsReceipt $receipt, bool $allComplete, bool $hasDiscrepancy): void
    {
        $title = $hasDiscrepancy
            ? "GRN Discrepancy Logged ({$receipt->grn_number})"
            : ($allComplete ? "Items Fully Received ({$receipt->grn_number})" : "Partial Delivery Received ({$receipt->grn_number})");

        $message = $hasDiscrepancy
            ? 'Damaged or rejected items were reported on delivery. Please review before matching.'
            : ($allComplete
                ? 'Full delivery confirmed. Finance can now perform 3-way invoice matching.'
                : 'Partial delivery recorded. Remaining items are still open.');

        Notification::create([
            'user_id' => (string) $requisition->user_id,
            'title' => $title,
            'message' => $message,
            'type' => $hasDiscrepancy ? 'warning' : 'success',
            'link' => '/requisition/'.$requisition->getKey(),
            'is_read' => false,
        ]);

        foreach (User::query()->where('role', User::ROLE_FINANCE)->where('is_active', '!=', false)->get() as $finance) {
            Notification::create([
                'user_id' => (string) $finance->getKey(),
                'title' => $hasDiscrepancy ? "GRN Discrepancy: {$receipt->grn_number}" : "Safe to Match: {$receipt->grn_number}",
                'message' => "{$receipt->received_by} logged goods receipt ({$receipt->status}) for {$requisition->requester}.",
                'type' => $hasDiscrepancy ? 'warning' : 'info',
                'link' => '/requisition/'.$requisition->getKey(),
                'is_read' => false,
            ]);
        }
    }

    private function normName(string $name): string
    {
        return strtolower(trim((string) preg_replace('/\s+/', ' ', $name)));
    }
}
