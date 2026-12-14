<?php

namespace App\Services;

use Carbon\Carbon;

class AnomalyRulesEvaluator
{
    /**
     * Evaluate all 5 procurement anomaly detection rules on normalized records.
     *
     * @param  array<int, array<string, mixed>>  $requisitions
     * @param  array<int, array<string, mixed>>  $vendors
     * @param  array<int, float>  $approvalThresholdsUsd
     * @return array<int, array<string, mixed>>
     */
    public function evaluate(
        array $requisitions,
        array $vendors = [],
        array $approvalThresholdsUsd = [500.0, 5000.0],
        ?Carbon $asOf = null
    ): array {
        $now = $asOf ? $asOf->copy() : now();

        return array_values(array_merge(
            $this->detectDuplicates($requisitions, $now),
            $this->detectSplitPos($requisitions, $approvalThresholdsUsd, $now),
            $this->detectUnitPriceOutliers($requisitions),
            $this->detectDuplicateBankAccounts($vendors, $requisitions),
            $this->detectVendorSpendSpikes($requisitions, $now)
        ));
    }

    /**
     * Rule 1: Potential Duplicate (same department + same total within 30 days).
     *
     * @param  array<int, array<string, mixed>>  $requisitions
     * @return array<int, array<string, mixed>>
     */
    public function detectDuplicates(array $requisitions, Carbon $now): array
    {
        $cutoff = $now->copy()->subDays(30);
        $groups = [];

        foreach ($requisitions as $req) {
            $created = ! empty($req['created_at']) ? Carbon::parse((string) $req['created_at']) : null;
            if ($created && $created->lt($cutoff)) {
                continue;
            }
            $dept = (string) ($req['department'] ?? 'Unknown');
            $total = round((float) ($req['total_price'] ?? 0), 2);
            if ($total <= 0) {
                continue;
            }
            $key = $dept.'|'.$total;
            $groups[$key][] = $req;
        }

        $anomalies = [];
        foreach ($groups as $items) {
            if (count($items) > 1) {
                $anomalies[] = [
                    'rule_code' => 'potential_duplicate',
                    'severity' => 'medium',
                    'type' => 'Potential Duplicate',
                    'description' => count($items).' requests from '.$items[0]['department'].' with identical total ('.$items[0]['total_price'].') in the last 30 days.',
                    'requests' => array_values(array_map(fn ($r) => (string) $r['id'], $items)),
                ];
            }
        }

        return $anomalies;
    }

    /**
     * Rule 2: Split-PO / Threshold Dodging (multiple requests by same requester/dept within 7 days,
     * each individually below an approval threshold while combined sum exceeds it).
     *
     * @param  array<int, array<string, mixed>>  $requisitions
     * @param  array<int, float>  $thresholdsUsd
     * @return array<int, array<string, mixed>>
     */
    public function detectSplitPos(array $requisitions, array $thresholdsUsd, Carbon $now): array
    {
        $cutoff = $now->copy()->subDays(7);
        $byActor = [];

        foreach ($requisitions as $req) {
            $created = ! empty($req['created_at']) ? Carbon::parse((string) $req['created_at']) : null;
            if ($created && $created->lt($cutoff)) {
                continue;
            }
            $key = (string) ($req['user_id'] ?? $req['requester'] ?? 'unknown').'|'.(string) ($req['department'] ?? '');
            $byActor[$key][] = $req;
        }

        $anomalies = [];
        foreach ($byActor as $group) {
            if (count($group) < 2) {
                continue;
            }

            foreach ($thresholdsUsd as $threshold) {
                $below = array_values(array_filter(
                    $group,
                    fn ($r) => (float) ($r['amount_usd'] ?? 0) > 0 && (float) ($r['amount_usd'] ?? 0) < $threshold
                ));

                if (count($below) < 2) {
                    continue;
                }

                $sum = round((float) array_sum(array_map(fn ($r) => (float) ($r['amount_usd'] ?? 0), $below)), 2);
                if ($sum >= $threshold) {
                    $anomalies[] = [
                        'rule_code' => 'split_po',
                        'severity' => 'high',
                        'type' => 'Split-PO Threshold Dodging',
                        'description' => count($below).' requests from '.($below[0]['requester'] ?? 'user').' ('.$below[0]['department'].') within 7 days are each under $'.number_format($threshold).' but total $'.number_format($sum, 2).'.',
                        'requests' => array_values(array_map(fn ($r) => (string) $r['id'], $below)),
                        'evidence' => [
                            'threshold_usd' => $threshold,
                            'combined_usd' => $sum,
                        ],
                    ];
                    break;
                }
            }
        }

        return $anomalies;
    }

    /**
     * Rule 3: Unit-Price Outliers (item unit price > 1.35x item median across >= 3 observations).
     *
     * @param  array<int, array<string, mixed>>  $requisitions
     * @return array<int, array<string, mixed>>
     */
    public function detectUnitPriceOutliers(array $requisitions): array
    {
        $pricesByItem = [];

        foreach ($requisitions as $req) {
            $rate = max(1.0, (float) ($req['exchange_rate'] ?? 1.0));
            $currency = strtoupper((string) ($req['currency'] ?? 'USD'));

            foreach ((array) ($req['items'] ?? []) as $item) {
                $name = strtolower(trim((string) ($item['name'] ?? '')));
                $rawPrice = (float) ($item['price'] ?? 0);
                if ($name === '' || $rawPrice <= 0) {
                    continue;
                }
                $unitUsd = $currency === 'IDR' ? round($rawPrice / $rate, 2) : round($rawPrice, 2);
                $pricesByItem[$name][] = [
                    'req_id' => (string) $req['id'],
                    'label' => (string) $item['name'],
                    'unit_usd' => $unitUsd,
                ];
            }
        }

        $anomalies = [];
        foreach ($pricesByItem as $entries) {
            if (count($entries) < 3) {
                continue;
            }

            $values = array_map(fn ($e) => $e['unit_usd'], $entries);
            sort($values);
            $mid = intdiv(count($values), 2);
            $median = count($values) % 2 === 0
                ? ($values[$mid - 1] + $values[$mid]) / 2.0
                : $values[$mid];

            if ($median <= 0) {
                continue;
            }

            foreach ($entries as $entry) {
                if ($entry['unit_usd'] > ($median * 1.35)) {
                    $pctAbove = round((($entry['unit_usd'] - $median) / $median) * 100, 1);
                    $anomalies[] = [
                        'rule_code' => 'unit_price_outlier',
                        'severity' => 'medium',
                        'type' => 'Unit-Price Outlier',
                        'description' => "'{$entry['label']}' priced at \${$entry['unit_usd']} is {$pctAbove}% above median (\${$median}).",
                        'requests' => [$entry['req_id']],
                        'evidence' => [
                            'unit_price_usd' => $entry['unit_usd'],
                            'median_usd' => round($median, 2),
                            'pct_above_median' => $pctAbove,
                        ],
                    ];
                }
            }
        }

        return $anomalies;
    }

    /**
     * Rule 4: Duplicate Bank Accounts shared across different vendor entities.
     *
     * @param  array<int, array<string, mixed>>  $vendors
     * @param  array<int, array<string, mixed>>  $requisitions
     * @return array<int, array<string, mixed>>
     */
    public function detectDuplicateBankAccounts(array $vendors, array $requisitions): array
    {
        $acctToVendors = [];

        foreach ($vendors as $v) {
            $vName = (string) ($v['name'] ?? 'Vendor');
            foreach ((array) ($v['bank_accounts'] ?? []) as $acct) {
                $num = preg_replace('/\D/', '', (string) ($acct['account_number'] ?? ''));
                $code = strtoupper(trim((string) ($acct['bank_code'] ?? '')));
                if ($num !== '') {
                    $acctToVendors[$code.'|'.$num][$vName] = true;
                }
            }
        }

        foreach ($requisitions as $req) {
            $num = preg_replace('/\D/', '', (string) ($req['vendor_account_number'] ?? ''));
            $code = strtoupper(trim((string) ($req['vendor_bank_code'] ?? '')));
            $vName = trim((string) ($req['vendor_account_name'] ?? ''));
            if ($num !== '' && $vName !== '') {
                $acctToVendors[$code.'|'.$num][$vName] = true;
            }
        }

        $anomalies = [];
        foreach ($acctToVendors as $key => $vendorMap) {
            if (count($vendorMap) > 1) {
                $names = array_keys($vendorMap);
                $anomalies[] = [
                    'rule_code' => 'duplicate_bank_account',
                    'severity' => 'high',
                    'type' => 'Duplicate Bank Account',
                    'description' => 'Multiple vendors share bank account ('.$key.'): '.implode(', ', $names).'.',
                    'requests' => [],
                    'evidence' => ['vendors' => $names],
                ];
            }
        }

        return $anomalies;
    }

    /**
     * Rule 5: Unusual Vendor / New Vendor Spend Spikes (>3x trailing average or first-month > $10,000).
     *
     * @param  array<int, array<string, mixed>>  $requisitions
     * @return array<int, array<string, mixed>>
     */
    public function detectVendorSpendSpikes(array $requisitions, Carbon $now): array
    {
        $monthStart = $now->copy()->startOfMonth();
        $currentSpend = [];
        $historicalByMonth = [];

        foreach ($requisitions as $req) {
            $vendor = trim((string) ($req['vendor_account_name'] ?? ''));
            $usd = (float) ($req['amount_usd'] ?? 0);
            if ($vendor === '' || $usd <= 0 || empty($req['created_at'])) {
                continue;
            }
            $dt = Carbon::parse((string) $req['created_at']);
            if ($dt->gte($monthStart)) {
                $currentSpend[$vendor] = ($currentSpend[$vendor] ?? 0.0) + $usd;
            } else {
                $mKey = $dt->format('Y-m');
                $historicalByMonth[$vendor][$mKey] = ($historicalByMonth[$vendor][$mKey] ?? 0.0) + $usd;
            }
        }

        $anomalies = [];
        foreach ($currentSpend as $vendor => $mtd) {
            $history = $historicalByMonth[$vendor] ?? [];
            if ($history === []) {
                if ($mtd >= 10000.0) {
                    $anomalies[] = [
                        'rule_code' => 'new_vendor_spike',
                        'severity' => 'medium',
                        'type' => 'New Vendor High Spend',
                        'description' => "First-time vendor '{$vendor}' accumulated \$".number_format($mtd, 2).' this month with no prior history.',
                        'requests' => [],
                    ];
                }

                continue;
            }

            $avgHist = array_sum($history) / count($history);
            if ($avgHist > 0 && $mtd >= ($avgHist * 3.0) && $mtd >= 2500.0) {
                $ratio = round($mtd / $avgHist, 1);
                $anomalies[] = [
                    'rule_code' => 'vendor_spend_spike',
                    'severity' => 'high',
                    'type' => 'Vendor Spend Spike',
                    'description' => "Vendor '{$vendor}' spend (\$".number_format($mtd, 2).") is {$ratio}x its historical monthly average (\$".number_format($avgHist, 2).').',
                    'requests' => [],
                ];
            }
        }

        return $anomalies;
    }
}
