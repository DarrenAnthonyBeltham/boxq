<?php

namespace App\Services\Ai;

use Carbon\Carbon;

/**
 * Safely parses natural-language procurement spend questions into a strictly validated filter schema.
 * Never builds raw database queries from user text.
 */
class NlSpendQueryParser
{
    private const KNOWN_DEPARTMENTS = ['Engineering', 'Marketing', 'Sales', 'HR', 'Finance', 'IT', 'Operations'];

    private const KNOWN_CATEGORIES = ['General', 'Hardware', 'Software', 'Office Supplies', 'Cloud & SaaS', 'Travel', 'Professional Services'];

    /**
     * @return array<string, mixed>
     */
    public function parse(string $prompt, ?Carbon $asOf = null): array
    {
        $now = $asOf ? $asOf->copy() : now();
        $lower = strtolower(trim($prompt));

        // 1. Departments
        $departments = [];
        foreach (self::KNOWN_DEPARTMENTS as $dept) {
            if (preg_match('/\b'.preg_quote(strtolower($dept), '/').'\b/', $lower)) {
                $departments[] = $dept;
            }
        }

        // 2. Categories
        $categories = [];
        foreach (self::KNOWN_CATEGORIES as $cat) {
            if (str_contains($lower, strtolower($cat))) {
                $categories[] = $cat;
            }
        }
        if ($categories === [] && str_contains($lower, 'cloud')) {
            $categories[] = 'Cloud & SaaS';
        }

        // 3. Currencies
        $currencies = [];
        if (preg_match('/\bidr\b|\brupiah\b/', $lower)) {
            $currencies[] = 'IDR';
        }
        if (preg_match('/\busd\b|\bdollar|\$/', $lower)) {
            $currencies[] = 'USD';
        }

        // 4. Amount thresholds ("above $10k", "over 5000", "under $1,000")
        $minAmountUsd = null;
        $maxAmountUsd = null;

        if (preg_match('/(?:above|over|more than|greater than|>)\s*\$?\s*([\d,.]+)\s*(k|m)?/i', $lower, $m)) {
            $minAmountUsd = $this->parseAmount($m[1], $m[2] ?? '');
        }
        if (preg_match('/(?:under|below|less than|<)\s*\$?\s*([\d,.]+)\s*(k|m)?/i', $lower, $m)) {
            $maxAmountUsd = $this->parseAmount($m[1], $m[2] ?? '');
        }

        // 5. Time range
        [$dateFrom, $dateTo, $periodLabel] = match (true) {
            str_contains($lower, 'last month') => [
                $now->copy()->subMonthNoOverflow()->startOfMonth(),
                $now->copy()->subMonthNoOverflow()->endOfMonth(),
                'last month',
            ],
            str_contains($lower, 'this quarter') => [
                $now->copy()->startOfQuarter(),
                $now->copy()->endOfDay(),
                'this quarter',
            ],
            str_contains($lower, 'last quarter') => [
                $now->copy()->subQuarter()->startOfQuarter(),
                $now->copy()->subQuarter()->endOfQuarter(),
                'last quarter',
            ],
            str_contains($lower, 'this year') || str_contains($lower, 'ytd') => [
                $now->copy()->startOfYear(),
                $now->copy()->endOfDay(),
                'year to date',
            ],
            str_contains($lower, 'last 30 days') => [
                $now->copy()->subDays(30)->startOfDay(),
                $now->copy()->endOfDay(),
                'last 30 days',
            ],
            default => [
                $now->copy()->startOfMonth(),
                $now->copy()->endOfDay(),
                'this month',
            ],
        };

        $dateBasis = match (true) {
            str_contains($lower, 'paid') => 'paid',
            str_contains($lower, 'po ') || str_contains($lower, 'purchase order') => 'po',
            default => 'approved',
        };

        return [
            'original_query' => $prompt,
            'period_label' => $periodLabel,
            'date_from' => $dateFrom->toDateString(),
            'date_to' => $dateTo->toDateString(),
            'date_basis' => $dateBasis,
            'departments' => $departments,
            'categories' => $categories,
            'currencies' => $currencies,
            'min_amount_usd' => $minAmountUsd,
            'max_amount_usd' => $maxAmountUsd,
        ];
    }

    private function parseAmount(string $numStr, string $suffix): float
    {
        $val = (float) str_replace(',', '', $numStr);
        $s = strtolower($suffix);
        if ($s === 'k') {
            $val *= 1000;
        } elseif ($s === 'm') {
            $val *= 1000000;
        }

        return round($val, 2);
    }
}
