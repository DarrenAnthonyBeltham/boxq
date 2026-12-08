<?php

namespace App\Http\Controllers;

use App\Services\ExchangeRateService;
use Illuminate\Http\JsonResponse;

class MetaController extends Controller
{
    public function show(ExchangeRateService $exchangeRates): JsonResponse
    {
        return response()->json([
            'registration_enabled' => (bool) config('boxq.registration.allow_public'),
            'currency' => [
                'base' => config('boxq.currency.base'),
                'allowed' => config('boxq.currency.allowed'),
                'usd_idr_rate' => $exchangeRates->usdIdrRate(),
            ],
            'tax_rate' => (float) config('boxq.tax.rate'),
            'approvals' => [
                'auto_approve_under_usd' => (float) config('boxq.approvals.auto_approve_under_usd'),
                'vp_above_usd' => (float) config('boxq.approvals.vp_above_usd'),
            ],
            'payments_enabled' => (bool) config('boxq.payments.enabled'),
            'attachment_max_kb' => (int) config('boxq.attachments.max_kb'),
        ]);
    }
}
