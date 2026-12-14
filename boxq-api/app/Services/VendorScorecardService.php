<?php

namespace App\Services;

use App\Models\GoodsReceipt;
use App\Models\Invoice;
use App\Models\PurchaseOrder;
use App\Models\Vendor;
use App\Models\VendorDispute;

class VendorScorecardService
{
    public function __construct(private readonly VendorScorecardCalculator $calculator) {}

    /**
     * Recompute and persist a vendor's live performance scorecard.
     *
     * @return array<string, mixed>
     */
    public function recompute(Vendor $vendor): array
    {
        $vendorId = (string) $vendor->getKey();
        $pos = PurchaseOrder::query()->where('vendor_id', $vendorId)->get();
        $grns = GoodsReceipt::query()->where('vendor_id', $vendorId)->get();
        $invoices = Invoice::query()->where('vendor_id', $vendorId)->get();
        $disputeCount = VendorDispute::query()->where('vendor_id', $vendorId)->count();

        $totalPos = $pos->whereNotIn('status', [PurchaseOrder::STATUS_CANCELLED])->count();
        $otifPos = 0;
        $responseHours = [];

        foreach ($pos as $po) {
            if (in_array($po->status, [PurchaseOrder::STATUS_RECEIVED, PurchaseOrder::STATUS_CLOSED], true)) {
                $poGrns = $grns->where('purchase_order_id', (string) $po->getKey());
                $hasDiscrepancy = $poGrns->contains(fn (GoodsReceipt $g) => $g->status === GoodsReceipt::STATUS_DISCREPANCY);
                $lastGrnDate = $poGrns->max('received_at') ?? $poGrns->max('created_at');
                $onTime = ! $po->delivery_date || ! $lastGrnDate || $lastGrnDate <= $po->delivery_date->endOfDay();

                if ($onTime && ! $hasDiscrepancy) {
                    $otifPos++;
                }
            }

            if ($po->sent_at && $po->acknowledged_at) {
                $responseHours[] = max(0, $po->sent_at->diffInMinutes($po->acknowledged_at) / 60.0);
            }
        }

        $acceptedQty = 0.0;
        $totalReceivedQty = 0.0;
        foreach ($grns as $grn) {
            $acc = $grn->totalAcceptedQty();
            $rej = $grn->totalRejectedQty();
            $dmg = $grn->totalDamagedQty();
            $acceptedQty += $acc;
            $totalReceivedQty += ($acc + $rej + $dmg);
        }

        $variances = [];
        foreach ($invoices as $inv) {
            $report = $inv->match_report;
            if (is_array($report) && isset($report['total_variance_pct'])) {
                $variances[] = abs((float) $report['total_variance_pct']);
            }
        }

        $summary = $this->calculator->calculate([
            'total_pos' => $totalPos,
            'otif_pos' => $otifPos,
            'accepted_qty' => $acceptedQty,
            'total_received_qty' => $totalReceivedQty,
            'avg_price_variance_pct' => count($variances) > 0 ? array_sum($variances) / count($variances) : 0.0,
            'avg_response_hours' => count($responseHours) > 0 ? array_sum($responseHours) / count($responseHours) : 0.0,
            'dispute_count' => $disputeCount,
        ]);

        $vendor->scorecard_summary = $summary;
        $vendor->save();

        return $summary;
    }
}
