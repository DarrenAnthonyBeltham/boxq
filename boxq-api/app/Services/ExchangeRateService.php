<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class ExchangeRateService
{
    public function usdIdrRate(): float
    {
        $seconds = max(60, (int) config('boxq.currency.fx_cache_seconds'));

        try {
            $rate = Cache::remember('boxq:fx:usd-idr', $seconds, function () {
                return $this->fetchRate();
            });
        } catch (Throwable $exception) {
            Log::warning('Exchange rate cache unavailable; fetching directly.', [
                'error' => $exception->getMessage(),
            ]);

            $rate = $this->fetchRate();
        }

        $rate = (float) $rate;

        if ($rate <= 0) {
            $rate = (float) config('boxq.currency.default_idr_rate');
        }

        return min(
            max($rate, (float) config('boxq.currency.min_idr_rate')),
            (float) config('boxq.currency.max_idr_rate')
        );
    }

    private function fetchRate(): float
    {
        try {
            $response = Http::timeout((int) config('boxq.currency.fx_timeout_seconds'))
                ->retry(2, 100)
                ->acceptJson()
                ->get((string) config('boxq.currency.fx_url'));

            if ($response->successful()) {
                $rate = (float) $response->json('rates.IDR');

                if ($rate > 0) {
                    return $rate;
                }
            }

            Log::warning('Exchange rate provider returned an unusable response.', [
                'status' => $response->status(),
            ]);
        } catch (Throwable $exception) {
            Log::warning('Exchange rate provider request failed.', [
                'error' => $exception->getMessage(),
            ]);
        }

        return (float) config('boxq.currency.default_idr_rate');
    }
}
