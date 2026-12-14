<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BudgetResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->getKey(),
            '_id' => (string) $this->getKey(),
            'department' => $this->department,
            'category' => $this->category,
            'period_type' => $this->period_type ?: 'monthly',
            'period_key' => $this->period_key,
            'currency' => $this->currency ?: 'USD',
            'monthly_limit' => $this->baseAllocatedAmount(),
            'allocated_amount' => $this->baseAllocatedAmount(),
            'rollover_amount' => round((float) ($this->rollover_amount ?? 0.0), 2),
            'reallocated_in' => round((float) ($this->reallocated_in ?? 0.0), 2),
            'reallocated_out' => round((float) ($this->reallocated_out ?? 0.0), 2),
            'effective_limit' => $this->effectiveLimit(),
            'soft_threshold_pct' => $this->softThresholdPct(),
            'hard_threshold_pct' => $this->hardThresholdPct(),
            'enforcement_mode' => $this->enforcementMode(),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
