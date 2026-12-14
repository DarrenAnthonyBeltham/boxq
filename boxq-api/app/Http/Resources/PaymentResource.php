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
            'invoice_id' => $this->invoice_id ? (string) $this->invoice_id : null,
            'purchase_order_id' => $this->purchase_order_id ? (string) $this->purchase_order_id : null,
            'batch_id' => $this->batch_id ? (string) $this->batch_id : null,
            'external_id' => $this->external_id,
            'provider' => $this->provider,
            'payment_method' => $this->payment_method ?? $this->provider,
            'provider_status' => $this->provider_status,
            'reference_number' => $this->reference_number,
            'amount' => (float) $this->amount,
            'currency' => $this->currency,
            'bank_code' => $this->bank_code,
            'account_number' => $this->account_number ? Str::mask((string) $this->account_number, '*', 2, -2) : null,
            'account_name' => $this->account_name,
            'status' => $this->status,
            'due_date' => $this->due_date?->toDateString(),
            'scheduled_for' => $this->scheduled_for?->toDateString(),
            'failure_reason' => $this->failure_reason,
            'retry_count' => (int) ($this->retry_count ?? 0),
            'parent_payment_id' => $this->parent_payment_id,
            'reconciled_at' => $this->reconciled_at,
            'reconciled_by' => $this->reconciled_by,
            'bank_statement_ref' => $this->bank_statement_ref,
            'notes' => $this->notes,
            'paid_at' => $this->paid_at,
            'created_at' => $this->created_at,
        ];
    }
}
