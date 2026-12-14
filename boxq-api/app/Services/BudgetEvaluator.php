<?php

namespace App\Services;

use App\Models\Budget;

class BudgetEvaluator
{
    /**
     * Evaluate budget status, soft warning, and hard block against REMAINING budget.
     *
     * @return array{
     *     limit: float,
     *     committed: float,
     *     spent: float,
     *     used: float,
     *     remaining: float,
     *     utilization_pct: float,
     *     projected_utilization_pct: float,
     *     soft_threshold_pct: float,
     *     hard_threshold_pct: float,
     *     enforcement_mode: string,
     *     soft_warning: bool,
     *     hard_block: bool,
     *     over_budget: bool,
     *     status: 'ok'|'soft_warning'|'over_budget'|'hard_block'
     * }
     */
    public function evaluate(
        float $effectiveLimit,
        float $committed,
        float $spent,
        float $requestedUsd,
        float $softThresholdPct = 80.0,
        float $hardThresholdPct = 100.0,
        string $enforcementMode = Budget::ENFORCEMENT_HARD_BLOCK
    ): array {
        $limit = max(0.0, round($effectiveLimit, 2));
        $committed = max(0.0, round($committed, 2));
        $spent = max(0.0, round($spent, 2));
        $requested = max(0.0, round($requestedUsd, 2));

        $used = round($committed + $spent, 2);
        $remaining = max(0.0, round($limit - $used, 2));

        if ($limit <= 0.0) {
            return [
                'limit' => 0.0,
                'committed' => $committed,
                'spent' => $spent,
                'used' => $used,
                'remaining' => 0.0,
                'utilization_pct' => 0.0,
                'projected_utilization_pct' => 0.0,
                'soft_threshold_pct' => $softThresholdPct,
                'hard_threshold_pct' => $hardThresholdPct,
                'enforcement_mode' => $enforcementMode,
                'soft_warning' => false,
                'hard_block' => false,
                'over_budget' => false,
                'status' => 'ok',
            ];
        }

        $projectedUsed = round($used + $requested, 2);
        $utilizationPct = round(($used / $limit) * 100, 2);
        $projectedUtilizationPct = round(($projectedUsed / $limit) * 100, 2);

        $hardCapAmount = round($limit * ($hardThresholdPct / 100), 2);
        $remainingBeforeHardCap = max(0.0, round($hardCapAmount - $used, 2));
        $exceedsHard = $requested > $remainingBeforeHardCap + 0.001;
        $overBudget = $projectedUsed > $limit + 0.001;

        $hardBlock = $exceedsHard && $enforcementMode === Budget::ENFORCEMENT_HARD_BLOCK;
        $softWarning = ! $hardBlock && ($projectedUtilizationPct >= $softThresholdPct || $overBudget);

        $status = match (true) {
            $hardBlock => 'hard_block',
            $overBudget => 'over_budget',
            $softWarning => 'soft_warning',
            default => 'ok',
        };

        return [
            'limit' => $limit,
            'committed' => $committed,
            'spent' => $spent,
            'used' => $used,
            'remaining' => $remaining,
            'utilization_pct' => $utilizationPct,
            'projected_utilization_pct' => $projectedUtilizationPct,
            'soft_threshold_pct' => $softThresholdPct,
            'hard_threshold_pct' => $hardThresholdPct,
            'enforcement_mode' => $enforcementMode,
            'soft_warning' => $softWarning,
            'hard_block' => $hardBlock,
            'over_budget' => $overBudget,
            'status' => $status,
        ];
    }
}
