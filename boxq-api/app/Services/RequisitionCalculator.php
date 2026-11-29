<?php

namespace App\Services;

class RequisitionCalculator
{
    public function __construct(private readonly ExchangeRateService $exchangeRates)
    {
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array{subtotal: float, tax_amount: float, total_price: float, total_price_usd: float, exchange_rate: float}
     */
    public function calculate(array $items, bool $hasTax, string $currency): array
    {
        $subtotal = 0.0;

        foreach ($items as $item) {
            $subtotal += (float) ($item['price'] ?? 0) * (int) ($item['qty'] ?? 0);
        }

        $subtotal = round($subtotal, 2);
        $taxAmount = $hasTax
            ? round($subtotal * (float) config('boxq.tax.rate'), 2)
            : 0.0;

        $totalPrice = round($subtotal + $taxAmount, 2);
        $exchangeRate = $this->exchangeRates->usdIdrRate();

        $totalPriceUsd = $currency === 'IDR'
            ? round($totalPrice / max($exchangeRate, 1), 2)
            : $totalPrice;

        return [
            'subtotal' => $subtotal,
            'tax_amount' => $taxAmount,
            'total_price' => $totalPrice,
            'total_price_usd' => $totalPriceUsd,
            'exchange_rate' => $exchangeRate,
        ];
    }
}
