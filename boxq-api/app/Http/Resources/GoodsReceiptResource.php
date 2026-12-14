<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class GoodsReceiptResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->getKey(),
            '_id' => (string) $this->getKey(),
            'grn_number' => $this->grn_number,
            'purchase_order_id' => $this->purchase_order_id ? (string) $this->purchase_order_id : null,
            'requisition_id' => (string) $this->requisition_id,
            'vendor_id' => $this->vendor_id ? (string) $this->vendor_id : null,
            'received_by' => $this->received_by,
            'received_at' => $this->received_at ?? $this->created_at,
            'warehouse_location' => $this->warehouse_location,
            'delivery_note_number' => $this->delivery_note_number,
            'notes' => $this->notes,
            'status' => $this->status,
            'items' => $this->items ?? [],
            'total_accepted_qty' => $this->totalAcceptedQty(),
            'total_rejected_qty' => $this->totalRejectedQty(),
            'total_damaged_qty' => $this->totalDamagedQty(),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
