<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PurchaseOrderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->getKey(),
            '_id' => (string) $this->getKey(),
            'po_number' => $this->po_number,
            'requisition_id' => (string) $this->requisition_id,
            'vendor_id' => (string) $this->vendor_id,
            'vendor_name' => $this->vendor_name,
            'department' => $this->department,
            'currency' => $this->currency,
            'status' => $this->status,
            'total_amount' => (float) $this->total_amount,
            'pdf_url' => $this->pdf_path
                ? route('purchase-orders.pdf', ['purchase_order' => (string) $this->getKey()])
                : null,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
