<?php

namespace App\Services;

use Carbon\Carbon;

class CashFlowForecastCalculator
{
    /**
     * Bucket upcoming payment obligations into overdue / 7d / 30d / 60d / 90d / 90+d buckets.
     * When $usdIdrRate is provided, cross-currency aggregate buckets and weekly_series are normalized to USD
     * while $byCurrency always preserves exact native-currency totals.
     *
     * @param  array<int, array{due_date: ?string, amount: float, currency: string, source: string, label?: string}>  $obligations
     * @return array<string, mixed>
     */
    public function calculate(array $obligations, ?Carbon $asOf = null, ?float $usdIdrRate = null): array
    {
        $today = ($asOf ? $asOf->copy() : now())->startOfDay();
        $fxRate = ($usdIdrRate !== null && $usdIdrRate > 0) ? $usdIdrRate : null;

        $buckets = [
            'overdue' => 0.0,
            'next_7_days' => 0.0,
            'days_8_to_30' => 0.0,
            'days_31_to_60' => 0.0,
            'days_61_to_90' => 0.0,
            'beyond_90_days' => 0.0,
        ];

        $byCurrency = [];
        $weeklySeries = [];

        for ($w = 0; $w < 12; $w++) {
            $weekStart = $today->copy()->addWeeks($w);
            $weeklySeries[$weekStart->format('Y-m-d')] = [
                'week_start' => $weekStart->format('Y-m-d'),
                'label' => $weekStart->format('d M'),
                'amount' => 0.0,
            ];
        }

        foreach ($obligations as $item) {
            $amount = round(max(0.0, (float) ($item['amount'] ?? 0)), 2);
            if ($amount <= 0) {
                continue;
            }

            $currency = strtoupper((string) ($item['currency'] ?? 'IDR'));
            $normalizedAmount = ($fxRate !== null && $currency === 'IDR')
                ? round($amount / $fxRate, 2)
                : $amount;

            $dueDate = ! empty($item['due_date'])
                ? Carbon::parse((string) $item['due_date'])->startOfDay()
                : $today->copy();

            $daysDiff = (int) $today->diffInDays($dueDate, false);

            $bucketKey = match (true) {
                $daysDiff < 0 => 'overdue',
                $daysDiff <= 7 => 'next_7_days',
                $daysDiff <= 30 => 'days_8_to_30',
                $daysDiff <= 60 => 'days_31_to_60',
                $daysDiff <= 90 => 'days_61_to_90',
                default => 'beyond_90_days',
            };

            $buckets[$bucketKey] = round($buckets[$bucketKey] + $normalizedAmount, 2);

            if (! isset($byCurrency[$currency])) {
                $byCurrency[$currency] = [
                    'overdue' => 0.0,
                    'next_7_days' => 0.0,
                    'days_8_to_30' => 0.0,
                    'days_31_to_60' => 0.0,
                    'days_61_to_90' => 0.0,
                    'beyond_90_days' => 0.0,
                    'total' => 0.0,
                ];
            }

            $byCurrency[$currency][$bucketKey] = round($byCurrency[$currency][$bucketKey] + $amount, 2);
            $byCurrency[$currency]['total'] = round($byCurrency[$currency]['total'] + $amount, 2);

            if ($daysDiff >= 0 && $daysDiff < 84) {
                $weekIndex = intdiv($daysDiff, 7);
                $weekKey = $today->copy()->addWeeks($weekIndex)->format('Y-m-d');
                if (isset($weeklySeries[$weekKey])) {
                    $weeklySeries[$weekKey]['amount'] = round($weeklySeries[$weekKey]['amount'] + $normalizedAmount, 2);
                }
            }
        }

        return [
            'as_of' => $today->toDateString(),
            'display_currency' => $fxRate !== null ? 'USD' : 'MIXED',
            'usd_idr_rate' => $fxRate,
            'total_scheduled_outflow' => round(array_sum($buckets), 2),
            'buckets' => $buckets,
            'by_currency' => $byCurrency,
            'weekly_series' => array_values($weeklySeries),
        ];
    }
}
