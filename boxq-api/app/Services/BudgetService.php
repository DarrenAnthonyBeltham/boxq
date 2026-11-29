<?php

namespace App\Services;

use App\Models\Budget;
use App\Models\Requisition;

class BudgetService
{
    /**
     * @return array{limit: float, spent: float, remaining: float}
     */
    public function snapshot(string $department): array
    {
        $budget = Budget::query()->where('department', $department)->first();
        $limit = $budget ? (float) $budget->monthly_limit : 0.0;
        $spent = $this->spentThisMonth($department);

        return [
            'limit' => round($limit, 2),
            'spent' => $spent,
            'remaining' => max(0, round($limit - $spent, 2)),
        ];
    }

    /**
     * @return array{limit: float, spent: float, remaining: float, hard_block: bool, over_budget: bool}
     */
    public function check(string $department, float $requestedUsd): array
    {
        $snapshot = $this->snapshot($department);

        if ($snapshot['limit'] <= 0) {
            return [
                ...$snapshot,
                'hard_block' => false,
                'over_budget' => false,
            ];
        }

        return [
            ...$snapshot,
            'hard_block' => $requestedUsd > $snapshot['limit'],
            'over_budget' => ($snapshot['spent'] + $requestedUsd) > $snapshot['limit'],
        ];
    }

    public function spentThisMonth(string $department): float
    {
        $requisitions = Requisition::query()
            ->where('department', $department)
            ->whereIn('status', Requisition::SPEND_STATUSES)
            ->where('created_at', '>=', now()->startOfMonth())
            ->get(['total_price', 'currency', 'exchange_rate', 'total_price_usd']);

        return round($requisitions->sum(fn (Requisition $requisition) => $requisition->baseAmountUsd()), 2);
    }
}
