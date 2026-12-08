<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;

class PaymentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->getKey(),
            '_id' => (string) $this->getKey(),
            'requisition_id' => (string) $this->requisition_id,
            'external_id' => $this->external_id,
            'provider' => $this->provider,
            'provider_status' => $this->provider_status,
            'amount' => (float) $this->amount,
            'currency' => $this->currency,
            'bank_code' => $this->bank_code,
            'account_number' => $this->account_number ? Str::mask((string) $this->account_number, '*', 2, -2) : null,
            'account_name' => $this->account_name,
            'status' => $this->status,
            'failure_reason' => $this->failure_reason,
            'paid_at' => $this->paid_at,
            'created_at' => $this->created_at,
        ];
    }
}
