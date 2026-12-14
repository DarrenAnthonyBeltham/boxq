<?php

namespace App\Services;

use App\Models\Budget;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\Requisition;
use App\Support\AnalyticsFilter;
use Carbon\Carbon;
use DomainException;

class AnalyticsReportsService
{
    public const SLUGS = [
        'budget-vs-actual-vs-committed',
        'aging-payables',
        'cycle-time-by-stage',
        'approval-bottlenecks-sla',
        'maverick-spend',
        'vendor-concentration',
        'price-variance',
        'tax-summary',
    ];

    public function __construct(private readonly BudgetService $budgets) {}

    /**
     * @return array<string, mixed>
     */
    public function run(string $slug, AnalyticsFilter $filter): array
    {
        return match ($slug) {
            'budget-vs-actual-vs-committed' => $this->budgetVsActual($filter),
            'aging-payables' => $this->agingPayables(),
            'cycle-time-by-stage' => $this->cycleTimeByStage($filter),
            'approval-bottlenecks-sla' => $this->approvalBottlenecks($filter),
            'maverick-spend' => $this->maverickSpend($filter),
            'vendor-concentration' => $this->vendorConcentration($filter),
            'price-variance' => $this->priceVariance($filter),
            'tax-summary' => $this->taxSummary($filter),
            default => throw new DomainException("Unknown analytics report: {$slug}"),
        };
    }

    private function budgetVsActual(AnalyticsFilter $filter): array
    {
        $query = Budget::query()->orderBy('department');
        if ($filter->departments !== []) {
            $query->whereIn('department', $filter->departments);
        }

        $rows = $query->get()->map(fn (Budget $b) => $this->budgets->snapshotForBudget($b))->values()->all();

        return [
            'report' => 'budget-vs-actual-vs-committed',
            'summary' => [
                'total_limit' => round((float) collect($rows)->sum('limit'), 2),
                'total_committed' => round((float) collect($rows)->sum('committed'), 2),
                'total_spent' => round((float) collect($rows)->sum('spent'), 2),
                'total_remaining' => round((float) collect($rows)->sum('remaining'), 2),
            ],
            'rows' => $rows,
        ];
    }

    private function agingPayables(): array
    {
        $today = now()->startOfDay();
        $buckets = [
            'current' => ['label' => 'Current (Not Due)', 'count' => 0, 'amount' => 0.0],
            '1_30' => ['label' => '1–30 Days Overdue', 'count' => 0, 'amount' => 0.0],
            '31_60' => ['label' => '31–60 Days Overdue', 'count' => 0, 'amount' => 0.0],
            '61_90' => ['label' => '61–90 Days Overdue', 'count' => 0, 'amount' => 0.0],
            '90_plus' => ['label' => '90+ Days Overdue', 'count' => 0, 'amount' => 0.0],
        ];

        $open = Invoice::query()
            ->whereIn('status', [Invoice::STATUS_SUBMITTED, Invoice::STATUS_APPROVED_FOR_PAYMENT, Invoice::STATUS_PARTIALLY_PAID])
            ->orderBy('due_date')
            ->limit(500)
            ->get();

        $fxRate = max(1.0, (float) config('boxq.currency.default_idr_rate', 15500));
        $rows = [];
        foreach ($open as $inv) {
            $remaining = $inv->remainingAmount();
            if ($remaining <= 0) {
                continue;
            }
            $remainingUsd = strtoupper((string) ($inv->currency ?: 'USD')) === 'IDR'
                ? round($remaining / $fxRate, 2)
                : round($remaining, 2);
            $due = $inv->due_date ? $inv->due_date->copy()->startOfDay() : $today;
            $daysPastDue = (int) $due->diffInDays($today, false);

            $key = match (true) {
                $daysPastDue <= 0 => 'current',
                $daysPastDue <= 30 => '1_30',
                $daysPastDue <= 60 => '31_60',
                $daysPastDue <= 90 => '61_90',
                default => '90_plus',
            };

            $buckets[$key]['count']++;
            $buckets[$key]['amount'] = round($buckets[$key]['amount'] + $remainingUsd, 2);

            $rows[] = [
                'invoice_id' => (string) $inv->getKey(),
                'invoice_number' => $inv->invoice_number,
                'vendor_name' => $inv->vendor_name,
                'currency' => $inv->currency,
                'due_date' => $due->toDateString(),
                'days_past_due' => max(0, $daysPastDue),
                'remaining_amount' => $remaining,
                'remaining_usd' => $remainingUsd,
                'bucket' => $key,
            ];
        }

        return [
            'report' => 'aging-payables',
            'currency' => 'USD',
            'buckets' => $buckets,
            'rows' => $rows,
        ];
    }

    private function cycleTimeByStage(AnalyticsFilter $filter): array
    {
        $reqs = Requisition::query()
            ->whereBetween('created_at', [$filter->dateFrom, $filter->dateTo])
            ->limit(1000)
            ->get(['approval_workflow', 'created_at', 'approved_at', 'po_issued_at', 'received_at', 'paid_at']);

        $durationsByStage = [];
        foreach ($reqs as $req) {
            $wf = $req->approval_workflow;
            if (is_array($wf) && ! empty($wf['steps'])) {
                foreach ($wf['steps'] as $step) {
                    if (! empty($step['started_at']) && ! empty($step['completed_at'])) {
                        $hours = Carbon::parse($step['started_at'])->diffInMinutes(Carbon::parse($step['completed_at'])) / 60.0;
                        $durationsByStage[(string) ($step['name'] ?? 'Approval')][] = max(0.0, $hours);
                    }
                }
            }
            if ($req->approved_at && $req->po_issued_at) {
                $durationsByStage['Approval -> PO'][] = max(0.0, $req->approved_at->diffInMinutes($req->po_issued_at) / 60.0);
            }
            if ($req->po_issued_at && $req->received_at) {
                $durationsByStage['PO -> GRN'][] = max(0.0, $req->po_issued_at->diffInMinutes($req->received_at) / 60.0);
            }
            if ($req->received_at && $req->paid_at) {
                $durationsByStage['GRN -> Paid'][] = max(0.0, $req->received_at->diffInMinutes($req->paid_at) / 60.0);
            }
        }

        $rows = [];
        foreach ($durationsByStage as $stage => $hoursList) {
            sort($hoursList);
            $count = count($hoursList);
            $p90Idx = (int) floor(($count - 1) * 0.9);
            $rows[] = [
                'stage' => $stage,
                'sample_size' => $count,
                'avg_hours' => round(array_sum($hoursList) / $count, 1),
                'p90_hours' => round($hoursList[$p90Idx], 1),
                'max_hours' => round(max($hoursList), 1),
            ];
        }

        return ['report' => 'cycle-time-by-stage', 'rows' => $rows];
    }

    private function approvalBottlenecks(AnalyticsFilter $filter): array
    {
        $pending = Requisition::query()
            ->where('status', Requisition::STATUS_PENDING)
            ->orderBy('created_at')
            ->limit(300)
            ->get(['requester', 'department', 'approval_stage', 'approval_workflow', 'total_price_usd', 'created_at']);

        $now = now();
        $byStage = [];
        $overdueRequests = [];

        foreach ($pending as $req) {
            $stage = (string) ($req->approval_stage ?: 'Manager');
            $wf = $req->approval_workflow;
            $slaDue = null;
            if (is_array($wf) && isset($wf['current_step_index'], $wf['steps'][$wf['current_step_index']]['sla_due_at'])) {
                $slaDue = Carbon::parse($wf['steps'][$wf['current_step_index']]['sla_due_at']);
            }

            $waitHours = $req->created_at ? round($req->created_at->diffInMinutes($now) / 60.0, 1) : 0.0;
            $breached = $slaDue ? $slaDue->isPast() : ($waitHours > 24.0);

            if (! isset($byStage[$stage])) {
                $byStage[$stage] = ['stage' => $stage, 'pending_count' => 0, 'sla_breached_count' => 0, 'total_wait_hours' => 0.0];
            }
            $byStage[$stage]['pending_count']++;
            $byStage[$stage]['total_wait_hours'] += $waitHours;
            if ($breached) {
                $byStage[$stage]['sla_breached_count']++;
                $overdueRequests[] = [
                    'id' => (string) $req->getKey(),
                    'requester' => $req->requester,
                    'department' => $req->department,
                    'stage' => $stage,
                    'amount_usd' => (float) $req->total_price_usd,
                    'wait_hours' => $waitHours,
                ];
            }
        }

        $rows = array_values(array_map(fn ($s) => [
            'stage' => $s['stage'],
            'pending_count' => $s['pending_count'],
            'sla_breached_count' => $s['sla_breached_count'],
            'avg_wait_hours' => round($s['total_wait_hours'] / max(1, $s['pending_count']), 1),
        ], $byStage));

        return [
            'report' => 'approval-bottlenecks-sla',
            'rows' => $rows,
            'overdue_requests' => $overdueRequests,
        ];
    }

    private function maverickSpend(AnalyticsFilter $filter): array
    {
        $catalogNames = Product::query()
            ->pluck('name')
            ->map(fn ($n) => strtolower(trim((string) $n)))
            ->flip()
            ->all();

        $reqs = Requisition::query()
            ->whereIn('status', Requisition::SPEND_STATUSES)
            ->whereBetween('created_at', [$filter->dateFrom, $filter->dateTo])
            ->limit(1000)
            ->get(['requester', 'department', 'items', 'total_price_usd', 'total_price', 'currency', 'exchange_rate', 'status']);

        $totalSpend = 0.0;
        $maverickSpend = 0.0;
        $rows = [];

        foreach ($reqs as $req) {
            $usd = $req->baseAmountUsd();
            $totalSpend += $usd;

            $offCatalogItems = [];
            foreach ((array) ($req->items ?? []) as $item) {
                $norm = strtolower(trim((string) ($item['name'] ?? '')));
                if ($norm !== '' && ! isset($catalogNames[$norm])) {
                    $offCatalogItems[] = $item['name'];
                }
            }

            if ($offCatalogItems !== []) {
                $maverickSpend += $usd;
                $rows[] = [
                    'requisition_id' => (string) $req->getKey(),
                    'requester' => $req->requester,
                    'department' => $req->department,
                    'amount_usd' => $usd,
                    'off_catalog_items' => $offCatalogItems,
                ];
            }
        }

        return [
            'report' => 'maverick-spend',
            'summary' => [
                'total_spend_usd' => round($totalSpend, 2),
                'maverick_spend_usd' => round($maverickSpend, 2),
                'maverick_pct' => $totalSpend > 0 ? round(($maverickSpend / $totalSpend) * 100, 1) : 0.0,
            ],
            'rows' => array_slice($rows, 0, 50),
        ];
    }

    private function vendorConcentration(AnalyticsFilter $filter): array
    {
        $match = $filter->toMongoMatch($filter->dateFrom, $filter->dateTo, Requisition::SPEND_STATUSES);
        $match['vendor_account_name'] = ['$nin' => [null, '']];

        $cursor = Requisition::raw(fn ($c) => $c->aggregate([
            ['$addFields' => ['_metric_date' => $filter->effectiveDateExpression(), '_usd' => ['$toDouble' => ['$ifNull' => ['$total_price_usd', 0]]]]],
            ['$match' => $match],
            ['$group' => ['_id' => '$vendor_account_name', 'total_usd' => ['$sum' => '$_usd'], 'orders' => ['$sum' => 1]]],
            ['$sort' => ['total_usd' => -1]],
        ]));

        $raw = iterator_to_array($cursor);
        $grandTotal = round((float) collect($raw)->sum('total_usd'), 2);
        $hhi = 0.0;
        $rows = [];

        foreach ($raw as $r) {
            $usd = round((float) $r['total_usd'], 2);
            $sharePct = $grandTotal > 0 ? round(($usd / $grandTotal) * 100, 2) : 0.0;
            $hhi += ($sharePct * $sharePct);
            $rows[] = [
                'vendor_name' => (string) $r['_id'],
                'spend_usd' => $usd,
                'orders' => (int) $r['orders'],
                'share_pct' => $sharePct,
            ];
        }

        $hhi = round($hhi, 0);
        $risk = $hhi >= 2500 ? 'High' : ($hhi >= 1500 ? 'Moderate' : 'Low');

        return [
            'report' => 'vendor-concentration',
            'summary' => [
                'total_vendor_spend_usd' => $grandTotal,
                'hhi_index' => $hhi,
                'concentration_risk' => $risk,
                'top_3_share_pct' => round((float) collect($rows)->take(3)->sum('share_pct'), 1),
            ],
            'rows' => array_slice($rows, 0, 20),
        ];
    }

    private function priceVariance(AnalyticsFilter $filter): array
    {
        $invoices = Invoice::query()
            ->whereBetween('created_at', [$filter->dateFrom, $filter->dateTo])
            ->orderBy('created_at', 'desc')
            ->limit(300)
            ->get();

        $fxRate = max(1.0, (float) config('boxq.currency.default_idr_rate', 15500));
        $rows = [];
        $totalVarianceUsd = 0.0;

        foreach ($invoices as $inv) {
            $report = $inv->match_report;
            if (! is_array($report)) {
                continue;
            }
            $var = (float) ($report['total_variance'] ?? 0);
            $varUsd = strtoupper((string) ($inv->currency ?: 'USD')) === 'IDR'
                ? round($var / $fxRate, 2)
                : round($var, 2);
            $totalVarianceUsd += $varUsd;
            if (abs($var) > 0.01) {
                $rows[] = [
                    'invoice_id' => (string) $inv->getKey(),
                    'invoice_number' => $inv->invoice_number,
                    'vendor_name' => $inv->vendor_name,
                    'currency' => $inv->currency,
                    'po_total' => (float) ($report['po_total'] ?? 0),
                    'invoice_total' => (float) ($report['invoice_total'] ?? $inv->total_amount),
                    'variance' => round($var, 2),
                    'variance_usd' => $varUsd,
                    'variance_pct' => (float) ($report['total_variance_pct'] ?? 0),
                    'match_status' => $inv->match_status,
                ];
            }
        }

        return [
            'report' => 'price-variance',
            'summary' => [
                'invoices_with_variance' => count($rows),
                'net_variance_usd' => round($totalVarianceUsd, 2),
            ],
            'rows' => $rows,
        ];
    }

    private function taxSummary(AnalyticsFilter $filter): array
    {
        $match = $filter->toMongoMatch($filter->dateFrom, $filter->dateTo, Requisition::SPEND_STATUSES);

        $cursor = Requisition::raw(fn ($c) => $c->aggregate([
            ['$addFields' => ['_metric_date' => $filter->effectiveDateExpression()]],
            ['$match' => $match],
            [
                '$group' => [
                    '_id' => [
                        'currency' => ['$ifNull' => ['$currency', 'USD']],
                        'department' => ['$ifNull' => ['$department', 'Unknown']],
                    ],
                    'subtotal' => ['$sum' => ['$toDouble' => ['$ifNull' => ['$subtotal', 0]]]],
                    'tax_amount' => ['$sum' => ['$toDouble' => ['$ifNull' => ['$tax_amount', 0]]]],
                    'total_price' => ['$sum' => ['$toDouble' => ['$ifNull' => ['$total_price', 0]]]],
                    'tx_count' => ['$sum' => 1],
                ],
            ],
            ['$sort' => ['tax_amount' => -1]],
        ]));

        $rows = [];
        foreach ($cursor as $r) {
            $rows[] = [
                'currency' => (string) $r['_id']['currency'],
                'department' => (string) $r['_id']['department'],
                'subtotal' => round((float) $r['subtotal'], 2),
                'tax_amount' => round((float) $r['tax_amount'], 2),
                'total_price' => round((float) $r['total_price'], 2),
                'tx_count' => (int) $r['tx_count'],
            ];
        }

        return ['report' => 'tax-summary', 'rows' => $rows];
    }
}
