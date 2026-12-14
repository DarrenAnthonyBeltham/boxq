<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;

class InvoiceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->getKey(),
            '_id' => (string) $this->getKey(),
            'invoice_number' => $this->invoice_number,
            'vendor_id' => $this->vendor_id ? (string) $this->vendor_id : null,
            'vendor_name' => $this->vendor_name,
            'purchase_order_id' => $this->purchase_order_id ? (string) $this->purchase_order_id : null,
            'requisition_id' => (string) $this->requisition_id,
            'currency' => $this->currency,
            'issue_date' => $this->issue_date?->toDateString(),
            'due_date' => $this->due_date?->toDateString(),
            'subtotal' => (float) ($this->subtotal ?? 0),
            'tax_amount' => (float) ($this->tax_amount ?? 0),
            'total_amount' => (float) ($this->total_amount ?? 0),
            'amount_paid' => (float) ($this->amount_paid ?? 0),
            'remaining_amount' => $this->remainingAmount(),
            'vendor_bank_code' => $this->vendor_bank_code,
            'vendor_account_number' => $this->vendor_account_number
                ? Str::mask((string) $this->vendor_account_number, '*', 2, -2)
                : null,
            'vendor_account_name' => $this->vendor_account_name,
            'items' => $this->items ?? [],
            'match_status' => $this->match_status,
            'match_report' => $this->match_report,
            'is_payable' => $this->isPayable(),
            'override_by_name' => $this->override_by_name,
            'override_reason' => $this->override_reason,
            'override_at' => $this->override_at,
            'status' => $this->status,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
