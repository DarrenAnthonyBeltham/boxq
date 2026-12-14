<?php

namespace Tests\Unit;

use App\Services\AnomalyRulesEvaluator;
use App\Support\AnalyticsFilter;
use Carbon\Carbon;
use PHPUnit\Framework\TestCase;

class AnalyticsAndAnomalyTest extends TestCase
{
    public function test_analytics_filter_builds_comparison_windows_and_date_basis_expressions(): void
    {
        $filter = new AnalyticsFilter(
            dateFrom: Carbon::create(2026, 12, 1)->startOfDay(),
            dateTo: Carbon::create(2026, 12, 10)->endOfDay(),
            dateBasis: AnalyticsFilter::BASIS_PAID,
            compareMode: 'previous_period',
            departments: ['Engineering'],
            currencies: ['USD']
        );

        $window = $filter->comparisonWindow();
        $this->assertNotNull($window);
        $this->assertSame('2026-11-21', $window[0]->toDateString());
        $this->assertSame('2026-11-30', $window[1]->toDateString());

        $expr = $filter->effectiveDateExpression();
        $this->assertSame('$paid_at', $expr['$ifNull'][0]);

        $match = $filter->toMongoMatch($filter->dateFrom, $filter->dateTo, ['Paid']);
        $this->assertSame(['$in' => ['Engineering']], $match['department']);
        $this->assertSame(['$in' => ['USD']], $match['currency']);
    }

    public function test_anomaly_evaluator_detects_split_po_outliers_bank_dupes_and_vendor_spikes(): void
    {
        $eval = new AnomalyRulesEvaluator;
        $asOf = Carbon::create(2026, 12, 14);

        $requisitions = [
            // Two requests under $5,000 within 7 days summing to $6,000 -> split_po
            [
                'id' => 'r1',
                'user_id' => 'u1',
                'requester' => 'Alice',
                'department' => 'IT',
                'currency' => 'USD',
                'total_price' => 3000,
                'amount_usd' => 3000,
                'exchange_rate' => 1,
                'items' => [['name' => 'Switch', 'price' => 100, 'qty' => 30]],
                'vendor_account_name' => 'Spike Vendor',
                'vendor_bank_code' => 'BCA',
                'vendor_account_number' => '111222333',
                'created_at' => '2026-12-10T10:00:00Z',
            ],
            [
                'id' => 'r2',
                'user_id' => 'u1',
                'requester' => 'Alice',
                'department' => 'IT',
                'currency' => 'USD',
                'total_price' => 3000,
                'amount_usd' => 3000,
                'exchange_rate' => 1,
                'items' => [['name' => 'Switch', 'price' => 100, 'qty' => 30]],
                'vendor_account_name' => 'Spike Vendor',
                'vendor_bank_code' => 'BCA',
                'vendor_account_number' => '111222333',
                'created_at' => '2026-12-12T10:00:00Z',
            ],
            // Unit-price outlier: Switch usually $100, here $200 (> 1.35x median)
            [
                'id' => 'r3',
                'user_id' => 'u2',
                'requester' => 'Bob',
                'department' => 'Operations',
                'currency' => 'USD',
                'total_price' => 200,
                'amount_usd' => 200,
                'exchange_rate' => 1,
                'items' => [['name' => 'Switch', 'price' => 200, 'qty' => 1]],
                'vendor_account_name' => 'Other Vendor',
                'vendor_bank_code' => 'BCA',
                'vendor_account_number' => '111222333', // Shared bank account with Spike Vendor!
                'created_at' => '2026-12-13T10:00:00Z',
            ],
            // Historical spend for Spike Vendor in Nov ($1,000 vs $6,000 MTD -> 6x spike!)
            [
                'id' => 'r4',
                'user_id' => 'u3',
                'requester' => 'Carol',
                'department' => 'IT',
                'currency' => 'USD',
                'total_price' => 1000,
                'amount_usd' => 1000,
                'exchange_rate' => 1,
                'items' => [['name' => 'Cable', 'price' => 10, 'qty' => 100]],
                'vendor_account_name' => 'Spike Vendor',
                'created_at' => '2026-11-10T10:00:00Z',
            ],
        ];

        $anomalies = $eval->evaluate($requisitions, [], [500.0, 5000.0], $asOf);
        $codes = array_column($anomalies, 'rule_code');

        $this->assertContains('potential_duplicate', $codes);
        $this->assertContains('split_po', $codes);
        $this->assertContains('unit_price_outlier', $codes);
        $this->assertContains('duplicate_bank_account', $codes);
        $this->assertContains('vendor_spend_spike', $codes);
    }
}
