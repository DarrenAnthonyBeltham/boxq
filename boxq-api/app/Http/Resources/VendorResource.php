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
            'payment_terms' => $this->payment_terms,
            'terms' => $this->payment_terms,
            'email' => $this->email,
            'address' => $this->address,
            'is_active' => $this->is_active !== false,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
