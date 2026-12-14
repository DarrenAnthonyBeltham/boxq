<?php

namespace App\Services;

class RfqComparisonEvaluator
{
    /**
     * Build a side-by-side quote comparison matrix with weighted scoring and baseline savings.
     *
     * @param  array<int, array<string, mixed>>  $rfqItems
     * @param  array<int, array<string, mixed>>  $quotes  Submitted quotes with vendor_id, vendor_name, total_amount, lead_time_days, vendor_quality_score, items[]
     * @return array<string, mixed>
     */
    public function compare(array $rfqItems, array $quotes): array
    {
        $baselineTotal = round((float) collect($rfqItems)->sum(
            fn ($i) => (float) ($i['qty'] ?? 0) * (float) ($i['baseline_unit_price'] ?? 0)
        ), 2);

        $submitted = array_values(array_filter(
            $quotes,
            fn (array $q) => (float) ($q['total_amount'] ?? 0) > 0
        ));

        if ($submitted === []) {
            return [
                'baseline_total' => $baselineTotal,
                'lowest_quote_total' => null,
                'average_quote_total' => null,
                'potential_savings' => 0.0,
                'ranked_quotes' => [],
                'line_matrix' => [],
            ];
        }

        $totals = array_map(fn ($q) => (float) $q['total_amount'], $submitted);
        $leadTimes = array_map(fn ($q) => max(1, (int) ($q['lead_time_days'] ?? 14)), $submitted);

        $lowestTotal = min($totals);
        $avgTotal = round(array_sum($totals) / count($totals), 2);
        $fastestLead = min($leadTimes);

        $ranked = [];
        foreach ($submitted as $q) {
            $total = (float) $q['total_amount'];
            $lead = max(1, (int) ($q['lead_time_days'] ?? 14));
            $qualityScore = (float) ($q['vendor_quality_score'] ?? 85.0);

            $priceScore = round(($lowestTotal / max(0.01, $total)) * 100, 1);
            $deliveryScore = round(($fastestLead / $lead) * 100, 1);
            $weightedScore = round(($priceScore * 0.60) + ($deliveryScore * 0.25) + ($qualityScore * 0.15), 1);

            $effectiveBaseline = $baselineTotal > 0 ? $baselineTotal : $avgTotal;
            $savingsVsBaseline = round(max(0.0, $effectiveBaseline - $total), 2);
            $savingsPct = $effectiveBaseline > 0 ? round(($savingsVsBaseline / $effectiveBaseline) * 100, 2) : 0.0;

            $ranked[] = [
                ...$q,
                'price_score' => $priceScore,
                'delivery_score' => $deliveryScore,
                'quality_score' => $qualityScore,
                'weighted_score' => $weightedScore,
                'savings_vs_baseline' => $savingsVsBaseline,
                'savings_pct' => $savingsPct,
                'is_lowest_price' => abs($total - $lowestTotal) < 0.01,
            ];
        }

        usort($ranked, fn ($a, $b) => $b['weighted_score'] <=> $a['weighted_score']);

        // Line-by-line matrix
        $lineMatrix = [];
        foreach ($rfqItems as $idx => $rfqLine) {
            $lineId = (string) ($rfqLine['line_id'] ?? ('line_'.$idx));
            $quotesForLine = [];
            $lineUnitPrices = [];

            foreach ($ranked as $q) {
                $matched = collect((array) ($q['items'] ?? []))->first(
                    fn ($item) => (string) ($item['rfq_line_id'] ?? '') === $lineId
                );
                $unitPrice = $matched ? (float) ($matched['unit_price'] ?? 0) : null;
                if ($unitPrice !== null && $unitPrice > 0) {
                    $lineUnitPrices[] = $unitPrice;
                }
                $quotesForLine[] = [
                    'quote_id' => $q['id'] ?? null,
                    'vendor_id' => $q['vendor_id'] ?? null,
                    'vendor_name' => $q['vendor_name'] ?? 'Vendor',
                    'unit_price' => $unitPrice,
                    'line_total' => $matched ? round((float) ($matched['qty'] ?? $rfqLine['qty'] ?? 0) * (float) $unitPrice, 2) : null,
                ];
            }

            $lowestUnit = $lineUnitPrices !== [] ? min($lineUnitPrices) : null;

            $lineMatrix[] = [
                'line_id' => $lineId,
                'name' => $rfqLine['name'] ?? 'Item '.($idx + 1),
                'qty' => (float) ($rfqLine['qty'] ?? 0),
                'baseline_unit_price' => (float) ($rfqLine['baseline_unit_price'] ?? 0),
                'lowest_unit_price' => $lowestUnit,
                'vendor_quotes' => array_map(fn ($vq) => [
                    ...$vq,
                    'is_lowest' => $lowestUnit !== null && $vq['unit_price'] !== null && abs($vq['unit_price'] - $lowestUnit) < 0.01,
                ], $quotesForLine),
            ];
        }

        $effectiveBase = $baselineTotal > 0 ? $baselineTotal : $avgTotal;

        return [
            'baseline_total' => $baselineTotal,
            'lowest_quote_total' => round($lowestTotal, 2),
            'average_quote_total' => $avgTotal,
            'potential_savings' => round(max(0.0, $effectiveBase - $lowestTotal), 2),
            'ranked_quotes' => $ranked,
            'line_matrix' => $lineMatrix,
        ];
    }
}
