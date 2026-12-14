<?php

namespace App\Services;

use App\Http\Resources\RequisitionResource;
use App\Models\Requisition;
use App\Support\AnalyticsFilter;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class AnalyticsService
{
    public function __construct(private readonly AnomalyDetectionService $anomalies) {}

    /**
     * Execute indexed MongoDB aggregation pipelines for the analytics dashboard.
     *
     * @return array<string, mixed>
     */
    public function getDashboardStats(?AnalyticsFilter $filter = null): array
    {
        $filter ??= new AnalyticsFilter(
            dateFrom: Carbon::now()->startOfMonth(),
            dateTo: Carbon::now()->endOfDay(),
            dateBasis: AnalyticsFilter::BASIS_APPROVED
        );

        $usdExpr = [
            '$cond' => [
                ['$ne' => ['$total_price_usd', null]],
                ['$toDouble' => '$total_price_usd'],
                [
                    '$cond' => [
                        ['$and' => [['$eq' => ['$currency', 'IDR']], ['$gt' => ['$exchange_rate', 0]]]],
                        ['$divide' => [['$toDouble' => '$total_price'], ['$toDouble' => '$exchange_rate']]],
                        ['$toDouble' => ['$ifNull' => ['$total_price', 0]]],
                    ],
                ],
            ],
        ];

        $matchStage = $filter->toMongoMatch($filter->dateFrom, $filter->dateTo, Requisition::SPEND_STATUSES);

        $pipeline = [
            [
                '$addFields' => [
                    '_metric_date' => $filter->effectiveDateExpression(),
                    '_usd_amount' => $usdExpr,
                    '_category_norm' => ['$ifNull' => ['$category', 'Uncategorized']],
                ],
            ],
            ['$match' => $matchStage],
            [
                '$facet' => [
                    'summary' => [
                        [
                            '$group' => [
                                '_id' => null,
                                'total_usd' => ['$sum' => '$_usd_amount'],
                                'request_count' => ['$sum' => 1],
                            ],
                        ],
                    ],
                    'by_department' => [
                        [
                            '$group' => [
                                '_id' => ['$ifNull' => ['$department', 'Unknown']],
                                'total_usd' => ['$sum' => '$_usd_amount'],
                            ],
                        ],
                        ['$sort' => ['total_usd' => -1]],
                    ],
                    'by_vendor' => [
                        ['$match' => ['vendor_account_name' => ['$nin' => [null, '']]]],
                        [
                            '$group' => [
                                '_id' => '$vendor_account_name',
                                'total_usd' => ['$sum' => '$_usd_amount'],
                                'order_count' => ['$sum' => 1],
                            ],
                        ],
                        ['$sort' => ['total_usd' => -1]],
                        ['$limit' => 15],
                    ],
                    'by_category' => [
                        [
                            '$group' => [
                                '_id' => '$_category_norm',
                                'total_usd' => ['$sum' => '$_usd_amount'],
                            ],
                        ],
                        ['$sort' => ['total_usd' => -1]],
                        ['$limit' => 12],
                    ],
                    'top_items' => [
                        ['$unwind' => '$items'],
                        [
                            '$project' => [
                                'item_name' => '$items.name',
                                'item_usd' => [
                                    '$let' => [
                                        'vars' => [
                                            'raw' => ['$multiply' => [['$toDouble' => ['$ifNull' => ['$items.price', 0]]], ['$toDouble' => ['$ifNull' => ['$items.qty', 0]]]]],
                                            'rate' => ['$cond' => [['$gt' => ['$exchange_rate', 0]], ['$toDouble' => '$exchange_rate'], 1]],
                                        ],
                                        'in' => [
                                            '$cond' => [
                                                ['$eq' => ['$currency', 'IDR']],
                                                ['$divide' => ['$$raw', '$$rate']],
                                                '$$raw',
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                        [
                            '$group' => [
                                '_id' => '$item_name',
                                'total_usd' => ['$sum' => '$item_usd'],
                            ],
                        ],
                        ['$sort' => ['total_usd' => -1]],
                        ['$limit' => 10],
                    ],
                    'daily_spend' => [
                        [
                            '$group' => [
                                '_id' => ['$dateToString' => ['format' => '%Y-%m-%d', 'date' => '$_metric_date']],
                                'total_usd' => ['$sum' => '$_usd_amount'],
                            ],
                        ],
                        ['$sort' => ['_id' => 1]],
                    ],
                    'cycle_time' => [
                        [
                            '$match' => [
                                'status' => ['$in' => [Requisition::STATUS_PAID, Requisition::STATUS_RECONCILED]],
                                'paid_at' => ['$ne' => null],
                                'created_at' => ['$ne' => null],
                            ],
                        ],
                        [
                            '$project' => [
                                'days' => ['$divide' => [['$subtract' => ['$paid_at', '$created_at']], 86400000]],
                            ],
                        ],
                        [
                            '$group' => [
                                '_id' => null,
                                'avg_days' => ['$avg' => '$days'],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $cursor = Requisition::raw(fn ($collection) => $collection->aggregate($pipeline));
        $facet = iterator_to_array($cursor)[0] ?? [];

        $summaryRow = $facet['summary'][0] ?? null;
        $totalPeriodSpend = round((float) ($summaryRow['total_usd'] ?? 0.0), 2);
        $requestCount = (int) ($summaryRow['request_count'] ?? 0);

        $spendingByDept = [];
        foreach ($facet['by_department'] ?? [] as $row) {
            $spendingByDept[(string) $row['_id']] = round((float) $row['total_usd'], 2);
        }

        $vendorAnalysis = [];
        foreach ($facet['by_vendor'] ?? [] as $row) {
            $vendorAnalysis[(string) $row['_id']] = round((float) $row['total_usd'], 2);
        }

        $categorySpend = [];
        foreach ($facet['by_category'] ?? [] as $row) {
            $categorySpend[(string) $row['_id']] = round((float) $row['total_usd'], 2);
        }

        $topItems = [];
        foreach ($facet['top_items'] ?? [] as $row) {
            if (! empty($row['_id'])) {
                $topItems[(string) $row['_id']] = round((float) $row['total_usd'], 2);
            }
        }

        $dailyMap = [];
        foreach ($facet['daily_spend'] ?? [] as $row) {
            $dailyMap[(string) $row['_id']] = round((float) $row['total_usd'], 2);
        }

        $burnRate = $this->buildBurnRateTrend($dailyMap, $filter->dateFrom, $filter->dateTo);
        $avgCycleDays = round((float) ($facet['cycle_time'][0]['avg_days'] ?? 0.0), 1);

        // Comparison period aggregation
        $comparison = null;
        if ($compWindow = $filter->comparisonWindow()) {
            [$compFrom, $compTo] = $compWindow;
            $compMatch = $filter->toMongoMatch($compFrom, $compTo, Requisition::SPEND_STATUSES);
            $compCursor = Requisition::raw(fn ($c) => $c->aggregate([
                ['$addFields' => ['_metric_date' => $filter->effectiveDateExpression(), '_usd_amount' => $usdExpr]],
                ['$match' => $compMatch],
                ['$group' => ['_id' => null, 'total_usd' => ['$sum' => '$_usd_amount'], 'count' => ['$sum' => 1]]],
            ]));
            $compRow = iterator_to_array($compCursor)[0] ?? null;
            $prevTotal = round((float) ($compRow['total_usd'] ?? 0.0), 2);
            $delta = round($totalPeriodSpend - $prevTotal, 2);
            $deltaPct = $prevTotal > 0 ? round(($delta / $prevTotal) * 100, 1) : ($totalPeriodSpend > 0 ? 100.0 : 0.0);

            $comparison = [
                'mode' => $filter->compareMode,
                'from' => $compFrom->toDateString(),
                'to' => $compTo->toDateString(),
                'previous_spend_usd' => $prevTotal,
                'delta_usd' => $delta,
                'delta_pct' => $deltaPct,
            ];
        }

        return [
            'filters' => $filter->toArray(),
            'request_count' => $requestCount,
            'total_spent_this_month_usd' => $totalPeriodSpend,
            'comparison' => $comparison,
            ...$burnRate,
            'spending_by_department' => $spendingByDept,
            'spending_by_category' => $categorySpend,
            'vendor_analysis' => $vendorAnalysis,
            'top_items' => $topItems,
            'avg_cycle_time_days' => $avgCycleDays,
            'anomalies' => $this->anomalies->detectAll(),
        ];
    }

    /**
     * Drill down from any chart dimension/value to the underlying paginated requisitions.
     */
    public function drilldown(AnalyticsFilter $filter, string $dimension, string $value, int $perPage = 15): array
    {
        $query = Requisition::query()
            ->whereIn('status', $filter->statuses !== [] ? $filter->statuses : Requisition::SPEND_STATUSES);

        $dateCol = match ($filter->dateBasis) {
            AnalyticsFilter::BASIS_PAID => 'paid_at',
            AnalyticsFilter::BASIS_PO => 'po_issued_at',
            AnalyticsFilter::BASIS_APPROVED => 'approved_at',
            default => 'created_at',
        };

        $query->where(function ($q) use ($dateCol, $filter) {
            $q->whereBetween($dateCol, [$filter->dateFrom, $filter->dateTo])
                ->orWhere(function ($fallback) use ($dateCol, $filter) {
                    $fallback->whereNull($dateCol)
                        ->whereBetween('created_at', [$filter->dateFrom, $filter->dateTo]);
                });
        });

        if ($filter->departments !== []) {
            $query->whereIn('department', $filter->departments);
        }
        if ($filter->currencies !== []) {
            $query->whereIn('currency', $filter->currencies);
        }
        if ($filter->categories !== []) {
            $query->whereIn('category', $filter->categories);
        }

        match ($dimension) {
            'department' => $query->where('department', $value),
            'vendor' => $query->where('vendor_account_name', $value),
            'category' => $value === 'Uncategorized'
                ? $query->where(fn ($q) => $q->whereNull('category')->orWhere('category', ''))
                : $query->where('category', $value),
            'item' => $query->where('items.name', $value),
            'status' => $query->where('status', $value),
            default => null,
        };

        /** @var LengthAwarePaginator $paginated */
        $paginated = $query->orderBy('created_at', 'desc')->paginate($perPage);

        return [
            'dimension' => $dimension,
            'value' => $value,
            'data' => RequisitionResource::collection($paginated->items())->resolve(),
            'meta' => [
                'current_page' => $paginated->currentPage(),
                'last_page' => $paginated->lastPage(),
                'total' => $paginated->total(),
            ],
        ];
    }

    /**
     * Build cumulative actual + projected burn-rate series across the requested window.
     *
     * @param  array<string, float>  $dailyMap  Map of 'YYYY-MM-DD' => usd spend
     * @return array<string, mixed>
     */
    private function buildBurnRateTrend(array $dailyMap, Carbon $from, Carbon $to): array
    {
        $endOfRange = $to->copy()->endOfDay();
        $today = now()->endOfDay();
        $projectionEnd = $to->isSameMonth($today) && $from->isSameMonth($today)
            ? $today->copy()->endOfMonth()
            : $endOfRange;

        $labels = [];
        $actualTrend = [];
        $projectedTrend = [];
        $cumulative = 0.0;
        $elapsedDays = 0;
        $totalDays = max(1, (int) $from->diffInDays($projectionEnd) + 1);

        $cursor = $from->copy()->startOfDay();
        $lastActualIdx = -1;

        while ($cursor->lte($projectionEnd)) {
            $key = $cursor->format('Y-m-d');
            $labels[] = $cursor->format('d M');

            if ($cursor->lte($today) && $cursor->lte($endOfRange)) {
                $cumulative = round($cumulative + (float) ($dailyMap[$key] ?? 0.0), 2);
                $actualTrend[] = $cumulative;
                $projectedTrend[] = null;
                $elapsedDays++;
                $lastActualIdx = count($labels) - 1;
            } else {
                $actualTrend[] = null;
                $projectedTrend[] = null;
            }

            $cursor->addDay();
        }

        $runRate = $elapsedDays > 0 ? ($cumulative / $elapsedDays) : 0.0;
        if ($lastActualIdx >= 0) {
            $projectedTrend[$lastActualIdx] = $cumulative;
            $runningProj = $cumulative;
            for ($i = $lastActualIdx + 1; $i < count($labels); $i++) {
                $runningProj = round($runningProj + $runRate, 2);
                $projectedTrend[$i] = $runningProj;
            }
        }

        return [
            'projected_total_month_spend' => round($runRate * $totalDays, 2),
            'trend_labels' => $labels,
            'actual_trend' => $actualTrend,
            'projected_trend' => $projectedTrend,
        ];
    }
}
