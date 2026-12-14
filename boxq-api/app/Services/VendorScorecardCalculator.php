<?php

namespace App\Services;

class VendorScorecardCalculator
{
    /**
     * Calculate vendor performance scorecard from delivery, quality, pricing, response, and dispute metrics.
     *
     * @param  array{
     *     total_pos: int,
     *     otif_pos: int,
     *     accepted_qty: float,
     *     total_received_qty: float,
     *     avg_price_variance_pct: float,
     *     avg_response_hours: float,
     *     dispute_count: int
     * }  $metrics
     * @return array<string, mixed>
     */
    public function calculate(array $metrics): array
    {
        $totalPos = max(0, (int) ($metrics['total_pos'] ?? 0));
        $otifPos = max(0, min($totalPos, (int) ($metrics['otif_pos'] ?? 0)));
        $acceptedQty = max(0.0, (float) ($metrics['accepted_qty'] ?? 0.0));
        $totalReceivedQty = max(0.0, (float) ($metrics['total_received_qty'] ?? 0.0));
        $avgPriceVariancePct = max(0.0, abs((float) ($metrics['avg_price_variance_pct'] ?? 0.0)));
        $avgResponseHours = max(0.0, (float) ($metrics['avg_response_hours'] ?? 0.0));
        $disputeCount = max(0, (int) ($metrics['dispute_count'] ?? 0));

        $otifPct = $totalPos > 0 ? round(($otifPos / $totalPos) * 100, 1) : 100.0;
        $qualityPct = $totalReceivedQty > 0 ? round(($acceptedQty / $totalReceivedQty) * 100, 1) : 100.0;

        // Price score: 100 at 0% variance, degrades by 5 points per 1% variance (floor 0)
        $priceScore = round(max(0.0, 100.0 - ($avgPriceVariancePct * 5.0)), 1);

        // Response score: 100 if <= 24h, degrades down to 0 at 124h
        $responseScore = $avgResponseHours <= 24.0
            ? 100.0
            : round(max(0.0, 100.0 - ($avgResponseHours - 24.0)), 1);

        // Dispute score: 100 if 0 disputes, -15 per dispute relative to volume (floor 0)
        $disputeScore = round(max(0.0, 100.0 - ($disputeCount * 15.0)), 1);

        $overallScore = round(
            ($otifPct * 0.30)
            + ($qualityPct * 0.30)
            + ($priceScore * 0.20)
            + ($responseScore * 0.10)
            + ($disputeScore * 0.10),
            1
        );

        $grade = match (true) {
            $overallScore >= 90.0 => 'A',
            $overallScore >= 80.0 => 'B',
            $overallScore >= 70.0 => 'C',
            default => 'D',
        };

        return [
            'overall_score' => $overallScore,
            'grade' => $grade,
            'otif_pct' => $otifPct,
            'quality_pct' => $qualityPct,
            'avg_price_variance_pct' => round($avgPriceVariancePct, 2),
            'avg_response_hours' => round($avgResponseHours, 1),
            'dispute_count' => $disputeCount,
            'evaluated_pos_count' => $totalPos,
            'breakdown' => [
                'otif_score' => $otifPct,
                'quality_score' => $qualityPct,
                'price_score' => $priceScore,
                'response_score' => $responseScore,
                'dispute_score' => $disputeScore,
            ],
            'computed_at' => now()->toISOString(),
        ];
    }
}
