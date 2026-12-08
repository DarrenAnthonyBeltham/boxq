<?php

namespace Tests\Unit;

use App\Services\ExchangeRateService;
use App\Services\RequisitionCalculator;
use Mockery;
use Tests\TestCase;

class RequisitionCalculatorTest extends TestCase
{
    public function test_it_calculates_usd_totals_with_tax(): void
    {
        config(['boxq.tax.rate' => 0.11]);

        $exchangeRates = Mockery::mock(ExchangeRateService::class);
        $exchangeRates->shouldReceive('usdIdrRate')->once()->andReturn(15500.0);

        $calculator = new RequisitionCalculator($exchangeRates);

        $result = $calculator->calculate([
            ['name' => 'Laptop', 'price' => 1000, 'qty' => 2],
            ['name' => 'Mouse', 'price' => 50, 'qty' => 2],
        ], true, 'USD');

        $this->assertSame(2100.0, $result['subtotal']);
        $this->assertSame(231.0, $result['tax_amount']);
        $this->assertSame(2331.0, $result['total_price']);
        $this->assertSame(2331.0, $result['total_price_usd']);
        $this->assertSame(15500.0, $result['exchange_rate']);
    }

    public function test_it_converts_idr_totals_to_usd_without_tax(): void
    {
        config(['boxq.tax.rate' => 0.11]);

        $exchangeRates = Mockery::mock(ExchangeRateService::class);
        $exchangeRates->shouldReceive('usdIdrRate')->once()->andReturn(15500.0);

        $calculator = new RequisitionCalculator($exchangeRates);

        $result = $calculator->calculate([
            ['name' => 'Desk', 'price' => 1550000, 'qty' => 2],
        ], false, 'IDR');

        $this->assertSame(3100000.0, $result['subtotal']);
        $this->assertSame(0.0, $result['tax_amount']);
        $this->assertSame(3100000.0, $result['total_price']);
        $this->assertSame(200.0, $result['total_price_usd']);
    }
}
