<?php

namespace App\Services\Ai;

use App\Models\Contract;
use App\Models\Invoice;
use App\Models\Requisition;
use App\Models\User;
use App\Models\Vendor;
use App\Services\BudgetService;
use Carbon\Carbon;

class AiProcurementService
{
    public function __construct(
        private readonly NlSpendQueryParser $nlParser,
        private readonly BudgetService $budgets
    ) {}

    /**
     * Generate a concise contextual brief for approvers (benchmark vs median, budget impact, risk).
     *
     * @return array<string, mixed>
     */
    public function approvalSummary(Requisition $requisition): array
    {
        $category = $requisition->category ?: null;
        $amountUsd = $requisition->baseAmountUsd();

        $peerQuery = Requisition::query()
            ->where('_id', '!=', $requisition->getKey())
            ->whereIn('status', Requisition::SPEND_STATUSES)
            ->where('created_at', '>=', now()->subDays(90));

        if ($category) {
            $peerQuery->where('category', $category);
        } else {
            $peerQuery->where('department', $requisition->department);
        }

        $peerAmounts = $peerQuery->limit(200)
            ->get(['total_price_usd', 'total_price', 'currency', 'exchange_rate'])
            ->map(fn (Requisition $r) => $r->baseAmountUsd())
            ->filter(fn ($v) => $v > 0)
            ->sort()
            ->values()
            ->all();

        $bullets = [];
        $risk = 'low';
        $pctVsMedian = null;

        if (count($peerAmounts) >= 2) {
            $mid = intdiv(count($peerAmounts), 2);
            $median = count($peerAmounts) % 2 === 0
                ? ($peerAmounts[$mid - 1] + $peerAmounts[$mid]) / 2.0
                : $peerAmounts[$mid];

            if ($median > 0) {
                $pctVsMedian = round((($amountUsd - $median) / $median) * 100, 1);
                $scopeLabel = $category ? "{$category} category" : "{$requisition->department} department";
                $direction = $pctVsMedian >= 0 ? 'above' : 'below';
                $bullets[] = 'This request ($'.number_format($amountUsd, 2).') is '.abs($pctVsMedian)."% {$direction} the 90-day {$scopeLabel} median (\$".number_format($median, 2).').';
                if ($pctVsMedian >= 25.0) {
                    $risk = 'medium';
                }
                if ($pctVsMedian >= 50.0) {
                    $risk = 'high';
                }
            }
        } else {
            $bullets[] = 'Request amount is $'.number_format($amountUsd, 2).' USD (limited 90-day historical peers for comparison).';
        }

        $budgetCheck = $this->budgets->check((string) $requisition->department, 0.0, $category);
        if ($budgetCheck['limit'] > 0) {
            $bullets[] = "{$requisition->department} budget utilization is {$budgetCheck['utilization_pct']}% (\$".number_format($budgetCheck['remaining'], 2).' remaining of $'.number_format($budgetCheck['limit'], 2).').';
            if ($budgetCheck['utilization_pct'] >= 90.0) {
                $risk = 'high';
            } elseif ($budgetCheck['utilization_pct'] >= 80.0 && $risk === 'low') {
                $risk = 'medium';
            }
        }

        if ($requisition->is_over_budget) {
            $bullets[] = 'Flagged as over budget — confirm executive justification before approving.';
            $risk = 'high';
        }

        return [
            'requisition_id' => (string) $requisition->getKey(),
            'risk_level' => $risk,
            'pct_vs_median' => $pctVsMedian,
            'headline' => $bullets[0] ?? 'Standard purchase request within normal thresholds.',
            'bullets' => $bullets,
        ];
    }

    /**
     * Explain a 3-way match report in plain English with a recommended Finance action.
     *
     * @return array<string, mixed>
     */
    public function explainMatch(Invoice $invoice): array
    {
        $report = is_array($invoice->match_report) ? $invoice->match_report : [];
        $explanations = [];
        $recommendedAction = 'Safe to schedule and disburse payment.';

        if (! empty($report['duplicate_flags'])) {
            $explanations[] = 'Potential duplicate invoice flagged ('.count($report['duplicate_flags']).' signal(s)). Hold disbursement and verify with vendor.';
            $recommendedAction = 'Hold payment — verify duplicate invoice before proceeding.';
        }

        foreach ((array) ($report['lines'] ?? []) as $line) {
            if (($line['status'] ?? 'matched') === 'matched') {
                continue;
            }
            $name = $line['name'] ?? 'Line item';
            if ((float) ($line['grn_accepted_qty'] ?? 0) < (float) ($line['invoice_qty'] ?? 0)) {
                $shortfall = round((float) $line['invoice_qty'] - (float) ($line['grn_accepted_qty'] ?? 0), 2);
                $explanations[] = "{$name}: Vendor invoiced {$line['invoice_qty']} units, but only {$line['grn_accepted_qty']} units were accepted on GRN (shortfall: {$shortfall}).";
                $recommendedAction = 'Await remaining delivery GRN or request a vendor credit note for undelivered/damaged units.';
            }
            if ((float) ($line['price_variance'] ?? 0) > 0.01) {
                $explanations[] = "{$name}: Invoiced unit price ({$line['invoice_unit_price']}) is {$line['price_variance_pct']}% above PO price ({$line['po_unit_price']}).";
                if (($line['status'] ?? '') === 'exception') {
                    $recommendedAction = 'Price exceeds configured tolerance — require vendor revision or Finance Director override.';
                }
            }
        }

        if ($explanations === []) {
            $explanations[] = 'All invoiced line quantities and unit prices match the Purchase Order and accepted Goods Receipts within policy tolerances.';
        }

        return [
            'invoice_id' => (string) $invoice->getKey(),
            'match_status' => $invoice->match_status,
            'recommended_action' => $recommendedAction,
            'explanations' => $explanations,
        ];
    }

    /**
     * Execute a safe natural-language spend query scoped by user role.
     *
     * @return array<string, mixed>
     */
    public function runNlSpendQuery(string $prompt, User $user): array
    {
        $parsed = $this->nlParser->parse($prompt);

        $query = Requisition::query()
            ->whereIn('status', Requisition::SPEND_STATUSES)
            ->whereBetween('created_at', [
                Carbon::parse($parsed['date_from'])->startOfDay(),
                Carbon::parse($parsed['date_to'])->endOfDay(),
            ]);

        if (! $user->isAdmin() && ! $user->isFinance() && ! $user->isVp()) {
            if ($user->isManager()) {
                $query->whereIn('department', array_values(array_unique(array_merge([$user->department], $user->delegatedDepartments()))));
            } else {
                $query->where('user_id', (string) $user->getKey());
            }
        }

        if ($parsed['departments'] !== []) {
            $query->whereIn('department', $parsed['departments']);
        }
        if ($parsed['categories'] !== []) {
            $query->whereIn('category', $parsed['categories']);
        }
        if ($parsed['currencies'] !== []) {
            $query->whereIn('currency', $parsed['currencies']);
        }
        if ($parsed['min_amount_usd'] !== null) {
            $query->where('total_price_usd', '>=', (float) $parsed['min_amount_usd']);
        }
        if ($parsed['max_amount_usd'] !== null) {
            $query->where('total_price_usd', '<=', (float) $parsed['max_amount_usd']);
        }

        $matches = $query->orderBy('total_price_usd', 'desc')->limit(50)->get();
        $totalUsd = round((float) $matches->sum(fn (Requisition $r) => $r->baseAmountUsd()), 2);

        $summary = 'Found '.$matches->count().' spend request(s) totaling $'.number_format($totalUsd, 2).' USD for '.$parsed['period_label'].'.';

        return [
            'parsed_filters' => $parsed,
            'summary' => $summary,
            'total_usd' => $totalUsd,
            'count' => $matches->count(),
            'results' => $matches->map(fn (Requisition $r) => [
                'id' => (string) $r->getKey(),
                'requester' => $r->requester,
                'department' => $r->department,
                'category' => $r->category ?: 'General',
                'vendor' => $r->vendor_account_name,
                'status' => $r->status,
                'currency' => $r->currency,
                'total_price' => (float) $r->total_price,
                'amount_usd' => $r->baseAmountUsd(),
                'created_at' => $r->created_at?->toDateString(),
            ])->values()->all(),
        ];
    }

    /**
     * Rank top eligible vendors based on contracted pricing, compliance, scorecard OTIF/quality, and preferred status.
     *
     * @param  array<int, string>  $itemNames
     * @return array<int, array<string, mixed>>
     */
    public function recommendVendors(array $itemNames = [], ?string $category = null): array
    {
        $vendors = Vendor::query()->where('is_active', '!=', false)->limit(200)->get();
        $contracts = Contract::query()->whereIn('status', [Contract::STATUS_ACTIVE, Contract::STATUS_EXPIRING])->get();

        $ranked = [];
        foreach ($vendors as $vendor) {
            if (! $vendor->canReceivePurchaseOrder()) {
                continue;
            }

            $score = 50.0;
            $reasons = [];

            if ($vendor->isPreferred()) {
                $score += 15.0;
                $reasons[] = 'Preferred supplier';
            }

            if ($vendor->compliance_status === Vendor::COMPLIANCE_COMPLIANT) {
                $score += 10.0;
                $reasons[] = 'KYC compliant';
            }

            $sc = $vendor->scorecard_summary;
            if (is_array($sc) && isset($sc['overall_score'])) {
                $score += ((float) $sc['overall_score'] * 0.25);
                $reasons[] = "Scorecard {$sc['overall_score']}/100 (OTIF {$sc['otif_pct']}%, Quality {$sc['quality_pct']}%)";
            }

            $vendorContract = $contracts->first(fn (Contract $c) => (string) $c->vendor_id === (string) $vendor->getKey() && $c->isActiveOn());
            if ($vendorContract) {
                $matchedRate = null;
                foreach ($itemNames as $itemName) {
                    if ($rate = $vendorContract->findAgreedPrice(null, $itemName, 1)) {
                        $matchedRate = $rate;
                        break;
                    }
                }
                if ($matchedRate) {
                    $score += 20.0;
                    $reasons[] = "Active contract rate ({$vendorContract->contract_number}: \${$matchedRate['agreed_unit_price']})";
                } else {
                    $score += 5.0;
                    $reasons[] = "Active contract ({$vendorContract->contract_number})";
                }
            }

            $ranked[] = [
                'vendor_id' => (string) $vendor->getKey(),
                'name' => $vendor->name,
                'email' => $vendor->email,
                'status' => $vendor->status,
                'compliance_status' => $vendor->compliance_status,
                'recommendation_score' => round(min(100.0, $score), 1),
                'reasons' => $reasons ?: ['Active directory vendor'],
            ];
        }

        usort($ranked, fn ($a, $b) => $b['recommendation_score'] <=> $a['recommendation_score']);

        return array_slice($ranked, 0, 5);
    }
}
