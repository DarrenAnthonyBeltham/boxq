<?php

namespace App\Services;

use App\Models\Contract;
use App\Models\SavingsRecord;
use Illuminate\Support\Collection;

class ContractPricingService
{
    /**
     * Evaluate requested line items against active contracts to detect rate agreements & off-contract price deviations.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @param  Collection<int, Contract>|array<int, Contract>|null  $contractsOverride
     * @return array<string, mixed>
     */
    public function evaluateItems(array $items, ?string $vendorId = null, Collection|array|null $contractsOverride = null): array
    {
        if ($contractsOverride !== null) {
            $contracts = collect($contractsOverride)->filter(fn (Contract $c) => $c->isActiveOn());
        } else {
            $q = Contract::query()->whereIn('status', [Contract::STATUS_ACTIVE, Contract::STATUS_EXPIRING]);
            if ($vendorId) {
                $q->where('vendor_id', $vendorId);
            }
            $contracts = $q->get()->filter(fn (Contract $c) => $c->isActiveOn());
        }

        $findings = [];
        $hasViolations = false;
        $totalPotentialSavings = 0.0;

        foreach ($items as $idx => $item) {
            $name = (string) ($item['name'] ?? '');
            $sku = isset($item['sku']) ? (string) $item['sku'] : null;
            $qty = max(1.0, (float) ($item['qty'] ?? 1));
            $requestedPrice = (float) ($item['price'] ?? $item['unit_price'] ?? 0);

            $bestMatch = null;
            foreach ($contracts as $contract) {
                $agreed = $contract->findAgreedPrice($sku, $name, $qty);
                if (! $agreed) {
                    continue;
                }
                $agreedPrice = (float) ($agreed['agreed_unit_price'] ?? 0);
                if ($bestMatch === null || $agreedPrice < $bestMatch['agreed_unit_price']) {
                    $bestMatch = [
                        'contract_id' => (string) $contract->getKey(),
                        'contract_number' => $contract->contract_number,
                        'vendor_id' => (string) $contract->vendor_id,
                        'vendor_name' => $contract->vendor_name,
                        'agreed_unit_price' => $agreedPrice,
                        'baseline_unit_price' => (float) ($agreed['baseline_unit_price'] ?? $requestedPrice),
                        'enforce_prices' => (bool) $contract->enforce_prices,
                    ];
                }
            }

            if (! $bestMatch) {
                $findings[] = [
                    'index' => $idx,
                    'name' => $name,
                    'has_contract' => false,
                    'violation' => false,
                ];

                continue;
            }

            $exceedsContract = $requestedPrice > ($bestMatch['agreed_unit_price'] + 0.001);
            $violation = $exceedsContract && $bestMatch['enforce_prices'];
            if ($violation) {
                $hasViolations = true;
            }

            $lineSavings = round(max(0.0, ($bestMatch['baseline_unit_price'] - $bestMatch['agreed_unit_price']) * $qty), 2);
            $totalPotentialSavings = round($totalPotentialSavings + $lineSavings, 2);

            $findings[] = [
                'index' => $idx,
                'name' => $name,
                'has_contract' => true,
                'requested_unit_price' => $requestedPrice,
                ...$bestMatch,
                'exceeds_contract_price' => $exceedsContract,
                'violation' => $violation,
                'potential_line_savings' => $lineSavings,
            ];
        }

        return [
            'has_violations' => $hasViolations,
            'total_potential_savings' => $totalPotentialSavings,
            'lines' => $findings,
        ];
    }

    /**
     * Aggregate procurement savings (baseline vs negotiated vs actual paid).
     *
     * @return array<string, mixed>
     */
    public function savingsSummary(?string $department = null): array
    {
        $query = SavingsRecord::query()->orderBy('recorded_at', 'desc');
        if ($department) {
            $query->where('department', $department);
        }

        $records = $query->limit(500)->get();

        $totalBaseline = round((float) $records->sum('baseline_amount_usd'), 2);
        $totalNegotiated = round((float) $records->sum('negotiated_amount_usd'), 2);
        $totalActualPaid = round((float) $records->sum(fn ($r) => (float) ($r->actual_paid_usd ?? 0)), 2);
        $totalNegotiatedSavings = round((float) $records->sum('negotiated_savings_usd'), 2);
        $totalRealizedSavings = round((float) $records->sum('realized_savings_usd'), 2);
        $savingsPct = $totalBaseline > 0 ? round(($totalNegotiatedSavings / $totalBaseline) * 100, 2) : 0.0;

        $byDepartment = $records
            ->groupBy('department')
            ->map(fn ($group) => [
                'baseline_usd' => round((float) $group->sum('baseline_amount_usd'), 2),
                'negotiated_usd' => round((float) $group->sum('negotiated_amount_usd'), 2),
                'savings_usd' => round((float) $group->sum('negotiated_savings_usd'), 2),
                'count' => $group->count(),
            ])
            ->all();

        return [
            'total_baseline_usd' => $totalBaseline,
            'total_negotiated_usd' => $totalNegotiated,
            'total_actual_paid_usd' => $totalActualPaid,
            'total_negotiated_savings_usd' => $totalNegotiatedSavings,
            'total_realized_savings_usd' => $totalRealizedSavings,
            'savings_rate_pct' => $savingsPct,
            'by_department' => $byDepartment,
            'records' => $records->take(50)->values()->all(),
        ];
    }
}
