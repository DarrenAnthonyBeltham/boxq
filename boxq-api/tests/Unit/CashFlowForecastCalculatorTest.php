<?php

namespace Tests\Unit;

use App\Services\CashFlowForecastCalculator;
use Carbon\Carbon;
use PHPUnit\Framework\TestCase;

class CashFlowForecastCalculatorTest extends TestCase
{
    public function test_buckets_obligations_across_overdue_and_future_horizons(): void
    {
        $calc = new CashFlowForecastCalculator;
        $asOf = Carbon::create(2026, 12, 14);

        $result = $calc->calculate([
            ['due_date' => '2026-12-10', 'amount' => 1000, 'currency' => 'IDR', 'source' => 'open_invoice'],
            ['due_date' => '2026-12-18', 'amount' => 2500, 'currency' => 'IDR', 'source' => 'scheduled_payment'],
            ['due_date' => '2027-01-02', 'amount' => 4000, 'currency' => 'IDR', 'source' => 'open_invoice'],
            ['due_date' => '2027-02-01', 'amount' => 3000, 'currency' => 'USD', 'source' => 'open_invoice'],
            ['due_date' => '2027-03-05', 'amount' => 1500, 'currency' => 'USD', 'source' => 'open_invoice'],
            ['due_date' => '2027-06-01', 'amount' => 500, 'currency' => 'USD', 'source' => 'open_invoice'],
        ], $asOf);

        $this->assertSame(1000.0, $result['buckets']['overdue']);
        $this->assertSame(2500.0, $result['buckets']['next_7_days']);
        $this->assertSame(4000.0, $result['buckets']['days_8_to_30']);
        $this->assertSame(3000.0, $result['buckets']['days_31_to_60']);
        $this->assertSame(1500.0, $result['buckets']['days_61_to_90']);
        $this->assertSame(500.0, $result['buckets']['beyond_90_days']);
        $this->assertSame(12500.0, $result['total_scheduled_outflow']);
        $this->assertSame(7500.0, $result['by_currency']['IDR']['total']);
        $this->assertSame(5000.0, $result['by_currency']['USD']['total']);
        $this->assertCount(12, $result['weekly_series']);
    }
}
