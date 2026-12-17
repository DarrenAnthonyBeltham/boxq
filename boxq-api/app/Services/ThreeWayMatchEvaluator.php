<?php

namespace App\Services;

use App\Models\Invoice;

class ThreeWayMatchEvaluator
{
    /**
     * Perform PO <-> GRN <-> Invoice 3-way matching with configurable tolerances.
     *
     * @param  array<int, array<string, mixed>>  $poLines
     * @param  array<string, float>  $grnAcceptedByKey  Map of line_id (or normalized item name) => accepted qty
     * @param  array<int, array<string, mixed>>  $invoiceLines
     * @param  array{price_tolerance_pct?: float, qty_tolerance_pct?: float, amount_tolerance?: float}  $tolerances
     * @param  array<int, array<string, mixed>>  $duplicateFlags
     * @return array<string, mixed>
     */
    public function evaluate(
        array $poLines,
        array $grnAcceptedByKey,
        array $invoiceLines,
        float $poTotal,
        float $invoiceTotal,
        array $tolerances = [],
        array $duplicateFlags = [],
        array $priorInvoicedByKey = []
    ): array {
        $priceTolPct = max(0.0, (float) ($tolerances['price_tolerance_pct'] ?? 2.0));
        $qtyTolPct = max(0.0, (float) ($tolerances['qty_tolerance_pct'] ?? 0.0));
        $amountTol = max(0.0, (float) ($tolerances['amount_tolerance'] ?? 5.0));

        $poIndexById = [];
        $poIndexByName = [];

        foreach ($poLines as $idx => $line) {
            $lineId = (string) ($line['line_id'] ?? ('line_'.$idx));
            $nameKey = $this->normName((string) ($line['name'] ?? ''));
            $normalized = [
                'line_id' => $lineId,
                'name' => (string) ($line['name'] ?? ''),
                'qty' => (float) ($line['qty'] ?? 0),
                'unit_price' => (float) ($line['unit_price'] ?? $line['price'] ?? 0),
            ];
            $poIndexById[$lineId] = $normalized;
            if ($nameKey !== '') {
                $poIndexByName[$nameKey] = $normalized;
            }
        }

        $lineResults = [];
        $hasException = false;
        $hasTolerance = false;

        foreach ($invoiceLines as $idx => $invLine) {
            $invLineId = isset($invLine['po_line_id']) ? (string) $invLine['po_line_id'] : null;
            $invName = (string) ($invLine['name'] ?? $invLine['description'] ?? 'Item '.($idx + 1));
            $invQty = (float) ($invLine['qty'] ?? 0);
            $invUnitPrice = (float) ($invLine['unit_price'] ?? $invLine['price'] ?? 0);

            $poLine = ($invLineId && isset($poIndexById[$invLineId]))
                ? $poIndexById[$invLineId]
                : ($poIndexByName[$this->normName($invName)] ?? null);

            if (! $poLine) {
                $hasException = true;
                $lineResults[] = [
                    'po_line_id' => $invLineId,
                    'name' => $invName,
                    'po_qty' => 0.0,
                    'grn_accepted_qty' => 0.0,
                    'invoice_qty' => $invQty,
                    'po_unit_price' => 0.0,
                    'invoice_unit_price' => $invUnitPrice,
                    'qty_variance' => $invQty,
                    'price_variance' => $invUnitPrice,
                    'price_variance_pct' => 100.0,
                    'status' => 'exception',
                    'issues' => ['Invoice line does not match any PO line item.'],
                ];

                continue;
            }

            $grnQty = (float) ($grnAcceptedByKey[$poLine['line_id']]
                ?? $grnAcceptedByKey[$this->normName($poLine['name'])]
                ?? 0.0);
            $priorInvoicedQty = (float) ($priorInvoicedByKey[$poLine['line_id']]
                ?? $priorInvoicedByKey[$this->normName($poLine['name'])]
                ?? 0.0);
            $cumulativeInvQty = round($invQty + $priorInvoicedQty, 4);

            $issues = [];
            $lineStatus = 'matched';

            // Quantity check against GRN accepted qty and PO ordered qty (accounting for prior invoices)
            $maxAllowedByGrn = $grnQty * (1 + ($qtyTolPct / 100.0));
            $maxAllowedByPo = $poLine['qty'] * (1 + ($qtyTolPct / 100.0));
            $qtyVariance = round($cumulativeInvQty - $grnQty, 4);

            if ($grnQty <= 0 && $invQty > 0) {
                $issues[] = 'No accepted Goods Receipt (GRN) quantity on file for this line.';
                $lineStatus = 'exception';
            } elseif ($cumulativeInvQty > $maxAllowedByGrn + 0.0001) {
                $issues[] = $priorInvoicedQty > 0
                    ? "Cumulative invoiced qty ({$cumulativeInvQty}) exceeds accepted GRN qty ({$grnQty})."
                    : "Invoiced qty ({$invQty}) exceeds accepted GRN qty ({$grnQty}).";
                $lineStatus = 'exception';
            } elseif ($cumulativeInvQty > $maxAllowedByPo + 0.0001) {
                $issues[] = "Cumulative invoiced qty ({$cumulativeInvQty}) exceeds PO ordered qty ({$poLine['qty']}).";
                $lineStatus = 'exception';
            } elseif ($cumulativeInvQty > $grnQty) {
                $issues[] = 'Quantity variance within tolerance.';
                $lineStatus = 'tolerance';
            }

            // Unit price check
            $priceVariance = round($invUnitPrice - $poLine['unit_price'], 4);
            $priceVariancePct = $poLine['unit_price'] > 0
                ? round((abs($priceVariance) / $poLine['unit_price']) * 100, 2)
                : ($invUnitPrice > 0 ? 100.0 : 0.0);

            if ($priceVariance > 0.0001) {
                if ($priceVariancePct > $priceTolPct) {
                    $issues[] = "Unit price exceeds PO price by {$priceVariancePct}% (tolerance: {$priceTolPct}%).";
                    $lineStatus = 'exception';
                } elseif ($lineStatus !== 'exception') {
                    $issues[] = "Unit price variance ({$priceVariancePct}%) within tolerance.";
                    $lineStatus = 'tolerance';
                }
            }

            if ($lineStatus === 'exception') {
                $hasException = true;
            } elseif ($lineStatus === 'tolerance') {
                $hasTolerance = true;
            }

            $lineResults[] = [
                'po_line_id' => $poLine['line_id'],
                'name' => $poLine['name'],
                'po_qty' => $poLine['qty'],
                'grn_accepted_qty' => $grnQty,
                'invoice_qty' => $invQty,
                'po_unit_price' => $poLine['unit_price'],
                'invoice_unit_price' => $invUnitPrice,
                'qty_variance' => $qtyVariance,
                'price_variance' => $priceVariance,
                'price_variance_pct' => $priceVariancePct,
                'status' => $lineStatus,
                'issues' => $issues,
            ];
        }

        // Header total variance check
        $totalVariance = round($invoiceTotal - $poTotal, 2);
        $totalVariancePct = $poTotal > 0 ? round((abs($totalVariance) / $poTotal) * 100, 2) : 0.0;
        $headerIssues = [];

        if ($totalVariance > $amountTol || $totalVariancePct > $priceTolPct) {
            if ($totalVariance > 0.01) {
                $hasException = true;
                $headerIssues[] = "Invoice total exceeds PO total by {$totalVariance} ({$totalVariancePct}%).";
            }
        } elseif ($totalVariance > 0.01) {
            $hasTolerance = true;
            $headerIssues[] = "Invoice total differs by {$totalVariance} (within tolerance).";
        }

        if ($duplicateFlags !== []) {
            $hasException = true;
            $headerIssues[] = 'Potential duplicate invoice detected.';
        }

        $overallStatus = match (true) {
            $hasException => Invoice::MATCH_EXCEPTION,
            $hasTolerance => Invoice::MATCH_TOLERANCE,
            default => Invoice::MATCH_MATCHED,
        };

        return [
            'match_status' => $overallStatus,
            'po_total' => round($poTotal, 2),
            'invoice_total' => round($invoiceTotal, 2),
            'total_variance' => $totalVariance,
            'total_variance_pct' => $totalVariancePct,
            'tolerances' => [
                'price_tolerance_pct' => $priceTolPct,
                'qty_tolerance_pct' => $qtyTolPct,
                'amount_tolerance' => $amountTol,
            ],
            'lines' => $lineResults,
            'header_issues' => $headerIssues,
            'duplicate_flags' => $duplicateFlags,
            'evaluated_at' => now()->toISOString(),
        ];
    }

    private function normName(string $name): string
    {
        return strtolower(trim((string) preg_replace('/\s+/', ' ', $name)));
    }
}
