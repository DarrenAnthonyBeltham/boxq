<?php

namespace App\Services;

use App\Models\Requisition;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class AnalyticsService
{
    public function getDashboardStats(): array
    {
        $now = Carbon::now();
        $monthStart = $now->copy()->startOfMonth();

        $allRequisitions = Requisition::query()->get();
        $validRequisitions = $allRequisitions->whereIn('status', Requisition::SPEND_STATUSES);

        return [
            'total_spent_this_month_usd' => $this->calculateMtdSpend($validRequisitions, $monthStart),
            ...$this->calculateBurnRate($validRequisitions, $monthStart, $now->daysInMonth, $now->day),
            'spending_by_department' => $this->calculateDepartmentSpend($validRequisitions),
            'vendor_analysis' => $this->calculateVendorSpend($validRequisitions),
            'top_items' => $this->calculateCategorySpend($validRequisitions),
            'avg_cycle_time_days' => $this->calculateCycleTime($allRequisitions),
            'anomalies' => $this->detectAnomalies($allRequisitions),
        ];
    }

    private function calculateMtdSpend(Collection $requisitions, Carbon $monthStart): float
    {
        return round(
            $requisitions
                ->filter(fn (Requisition $requisition) => $requisition->created_at && $requisition->created_at->gte($monthStart))
                ->sum(fn (Requisition $requisition) => $requisition->baseAmountUsd()),
            2
        );
    }

    private function calculateBurnRate(Collection $requisitions, Carbon $monthStart, int $daysInMonth, int $currentDay): array
    {
        $dailySpends = array_fill(1, $daysInMonth, 0.0);

        foreach ($requisitions as $requisition) {
            if (! $requisition->created_at || $requisition->created_at->lt($monthStart)) {
                continue;
            }

            $dailySpends[$requisition->created_at->day] += $requisition->baseAmountUsd();
        }

        $cumulative = 0.0;
        $actualTrend = [];
        $projectedTrend = [];
        $labels = [];

        for ($day = 1; $day <= $daysInMonth; $day++) {
            $labels[] = 'Day '.$day;

            if ($day <= $currentDay) {
                $cumulative += $dailySpends[$day];
                $actualTrend[] = round($cumulative, 2);
                $projectedTrend[] = null;
            } else {
                $actualTrend[] = null;
            }
        }

        $runRate = $currentDay > 0 ? ($cumulative / $currentDay) : 0.0;

        $projectedCumulative = $cumulative;

        if ($currentDay > 0) {
            $projectedTrend[$currentDay - 1] = round($cumulative, 2);
        }

        for ($day = $currentDay + 1; $day <= $daysInMonth; $day++) {
            $projectedCumulative += $runRate;
            $projectedTrend[] = round($projectedCumulative, 2);
        }

        return [
            'projected_total_month_spend' => round($runRate * $daysInMonth, 2),
            'trend_labels' => $labels,
            'actual_trend' => $actualTrend,
            'projected_trend' => $projectedTrend,
        ];
    }

    private function calculateDepartmentSpend(Collection $requisitions): array
    {
        return $requisitions
            ->groupBy('department')
            ->map(fn (Collection $group) => round($group->sum(fn (Requisition $requisition) => $requisition->baseAmountUsd()), 2))
            ->sortDesc()
            ->all();
    }

    private function calculateVendorSpend(Collection $requisitions): array
    {
        return $requisitions
            ->filter(fn (Requisition $requisition) => filled($requisition->vendor_account_name))
            ->groupBy('vendor_account_name')
            ->map(fn (Collection $group) => round($group->sum(fn (Requisition $requisition) => $requisition->baseAmountUsd()), 2))
            ->sortDesc()
            ->take(10)
            ->all();
    }

    private function calculateCategorySpend(Collection $requisitions): array
    {
        $categorySpend = [];

        foreach ($requisitions as $requisition) {
            $items = $requisition->items;

            if (! is_array($items)) {
                continue;
            }

            $rate = max((float) $requisition->exchange_rate, 1);

            foreach ($items as $item) {
                if (! isset($item['name'], $item['price'], $item['qty'])) {
                    continue;
                }

                $itemTotal = (float) $item['price'] * (float) $item['qty'];
                $itemUsd = $requisition->currency === 'IDR' ? ($itemTotal / $rate) : $itemTotal;

                $categorySpend[$item['name']] = ($categorySpend[$item['name']] ?? 0) + $itemUsd;
            }
        }

        arsort($categorySpend);

        return array_slice($categorySpend, 0, 10);
    }

    private function calculateCycleTime(Collection $requisitions): float
    {
        $durations = $requisitions
            ->filter(fn (Requisition $requisition) => in_array($requisition->status, [
                Requisition::STATUS_PAID,
                Requisition::STATUS_RECONCILED,
            ], true) && $requisition->paid_at && $requisition->created_at)
            ->map(fn (Requisition $requisition) => $requisition->created_at->diffInDays($requisition->paid_at));

        return $durations->isNotEmpty() ? round($durations->average(), 1) : 0.0;
    }

    private function detectAnomalies(Collection $requisitions): array
    {
        $anomalies = [];
        $thirtyDaysAgo = Carbon::now()->subDays(30);

        $recent = $requisitions->filter(
            fn (Requisition $requisition) => $requisition->created_at && $requisition->created_at->gte($thirtyDaysAgo)
        );

        $grouped = $recent->groupBy(
            fn (Requisition $requisition) => $requisition->department.'_'.$requisition->total_price
        );

        foreach ($grouped as $group) {
            if ($group->count() > 1) {
                $anomalies[] = [
                    'type' => 'Potential Duplicate',
                    'description' => 'Multiple requests from '.$group->first()->department.' with the same total.',
                    'requests' => $group->map(fn (Requisition $requisition) => (string) $requisition->getKey())->values()->all(),
                ];
            }
        }

        return $anomalies;
    }
}
