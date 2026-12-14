<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class VendorResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->getKey(),
            '_id' => (string) $this->getKey(),
            'name' => $this->name,
            'tax_id' => $this->tax_id,
            'tax_id_normalized' => $this->tax_id_normalized,
            'payment_terms' => $this->payment_terms,
            'terms' => $this->payment_terms,
            'email' => $this->email,
            'address' => $this->address,
            'is_active' => $this->is_active !== false,
            'status' => $this->status ?: ($this->is_active === false ? 'suspended' : 'approved'),
            'compliance_status' => $this->compliance_status ?: 'incomplete',
            'categories' => $this->categories ?? [],
            'bank_accounts' => $this->bank_accounts ?? [],
            'kyc_documents' => $this->kyc_documents ?? [],
            'scorecard_summary' => $this->scorecard_summary,
            'block_reason' => $this->block_reason,
            'blocked_by' => $this->blocked_by,
            'blocked_at' => $this->blocked_at,
            'preferred_since' => $this->preferred_since,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
