<?php

namespace App\Services;

use App\Models\Requisition;
use App\Models\Vendor;

class AnomalyDetectionService
{
    public function __construct(private readonly AnomalyRulesEvaluator $evaluator) {}

    /**
     * @return array<int, array<string, mixed>>
     */
    public function detectAll(): array
    {
        $since = now()->subDays(180);

        $requisitions = Requisition::query()
            ->where('created_at', '>=', $since)
            ->orderBy('created_at', 'desc')
            ->limit(1500)
            ->get([
                '_id', 'user_id', 'requester', 'department', 'status', 'currency',
                'total_price', 'total_price_usd', 'exchange_rate', 'items',
                'vendor_account_name', 'vendor_bank_code', 'vendor_account_number',
                'created_at',
            ])
            ->map(fn (Requisition $r) => [
                'id' => (string) $r->getKey(),
                'user_id' => (string) $r->user_id,
                'requester' => $r->requester,
                'department' => $r->department,
                'status' => $r->status,
                'currency' => $r->currency,
                'total_price' => (float) $r->total_price,
                'amount_usd' => $r->baseAmountUsd(),
                'exchange_rate' => (float) ($r->exchange_rate ?? 1),
                'items' => $r->items ?? [],
                'vendor_account_name' => $r->vendor_account_name,
                'vendor_bank_code' => $r->vendor_bank_code,
                'vendor_account_number' => $r->vendor_account_number,
                'created_at' => $r->created_at?->toISOString(),
            ])
            ->all();

        $vendors = Vendor::query()
            ->where('is_active', '!=', false)
            ->limit(1000)
            ->get(['name', 'bank_accounts'])
            ->map(fn (Vendor $v) => [
                'name' => $v->name,
                'bank_accounts' => $v->bank_accounts ?? [],
            ])
            ->all();

        $thresholds = [
            (float) config('boxq.approvals.auto_approve_under_usd', 500),
            (float) config('boxq.approvals.vp_above_usd', 5000),
        ];

        return $this->evaluator->evaluate($requisitions, $vendors, $thresholds);
    }
}
