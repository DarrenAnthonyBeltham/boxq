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
            'version' => (int) ($this->version ?? 1),
            'requisition_id' => (string) $this->requisition_id,
            'vendor_id' => (string) $this->vendor_id,
            'vendor_name' => $this->vendor_name,
            'vendor_email' => $this->vendor_email,
            'department' => $this->department,
            'currency' => $this->currency,
            'status' => $this->status,
            'fulfillment_status' => $this->fulfillment_status ?: ($this->status === 'Received' || $this->status === 'Closed' ? 'Delivered' : ($this->status === 'Partially Received' ? 'Partially Delivered' : ($this->status === 'Acknowledged' ? 'Acknowledged' : 'Pending'))),
            'shipping_carrier' => $this->shipping_carrier,
            'tracking_number' => $this->tracking_number,
            'expected_delivery_date' => $this->expected_delivery_date,
            'shipped_at' => $this->shipped_at,
            'delivered_at' => $this->delivered_at,
            'fulfillment_notes' => $this->fulfillment_notes,
            'fulfillment_history' => $this->fulfillment_history ?? [],
            'subtotal' => (float) ($this->subtotal ?? $this->total_amount),
            'tax_amount' => (float) ($this->tax_amount ?? 0),
            'total_amount' => (float) $this->total_amount,
            'payment_terms' => $this->payment_terms,
            'delivery_date' => $this->delivery_date?->toDateString(),
            'shipping_address' => $this->shipping_address,
            'terms_and_conditions' => $this->terms_and_conditions,
            'items' => $this->items ?? [],
            'amendments' => $this->amendments ?? [],
            'vendor_signature' => $this->vendor_signature,
            'document_hash_sha256' => $this->document_hash_sha256,
            'sent_at' => $this->sent_at,
            'sent_by' => $this->sent_by,
            'acknowledged_at' => $this->acknowledged_at,
            'closed_at' => $this->closed_at,
            'closed_by' => $this->closed_by,
            'cancelled_at' => $this->cancelled_at,
            'cancelled_by' => $this->cancelled_by,
            'cancel_reason' => $this->cancel_reason,
            'pdf_url' => $this->pdf_path
                ? route('purchase-orders.pdf', ['purchase_order' => (string) $this->getKey()])
                : null,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
