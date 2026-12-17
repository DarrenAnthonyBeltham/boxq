<?php

namespace App\Http\Resources;

use App\Models\Requisition;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class RequisitionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = $request->user();
        $isInternal = ! ($user?->isVendor() ?? false);
        $canViewSensitive = $user?->can('viewSensitive', $this->resource) ?? false;

        return [
            'id' => (string) $this->getKey(),
            '_id' => (string) $this->getKey(),
            'user_id' => (string) $this->user_id,
            'requester' => $this->requester,
            'department' => $this->department,
            'category' => $this->category,
            'justification' => $this->when($isInternal, $this->justification),
            'items' => $this->items ?? [],
            'subtotal' => (float) ($this->subtotal ?? 0),
            'has_tax' => (bool) $this->has_tax,
            'tax_amount' => (float) ($this->tax_amount ?? 0),
            'total_price' => (float) ($this->total_price ?? 0),
            'total_price_usd' => (float) ($this->total_price_usd ?? 0),
            'total_idr' => $this->totalIdr(),
            'base_amount_usd' => $this->baseAmountUsd(),
            'expected_invoice_idr' => $this->expectedInvoiceIdr(),
            'remaining_idr' => $this->remainingIdr(),
            'currency' => $this->currency,
            'exchange_rate' => (float) ($this->exchange_rate ?? 1),
            'cost_centers' => $this->when($isInternal, $this->cost_centers ?? []),
            'status' => $this->status,
            'approval_stage' => $this->when($isInternal, $this->approval_stage),
            'approval_workflow' => $this->when($isInternal, $this->approval_workflow),
            'stage_history' => $this->when($isInternal, $this->stage_history ?? []),
            'attachment' => $this->when($isInternal, $this->attachment),
            'invoice_attachment' => $this->invoice_attachment,
            'invoice_amount' => $this->invoice_amount,
            'is_over_budget' => $this->when($isInternal, (bool) $this->is_over_budget),
            'budget_status' => $this->when($isInternal, $this->budget_status),
            'amount_paid' => (float) ($this->amount_paid ?? 0),
            'reason' => $this->when($isInternal, $this->reason),
            'vendor_account_name' => $this->vendor_account_name,
            'vendor_email' => $this->vendor_email,
            'vendor_address' => $this->vendor_address,
            'vendor_tax_id' => $this->vendor_tax_id,
            'vendor_payment_terms' => $this->vendor_payment_terms,
            'po_number' => $this->po_number,
            'fulfillment_status' => $this->fulfillment_status,
            'shipping_carrier' => $this->shipping_carrier,
            'tracking_number' => $this->tracking_number,
            'expected_delivery_date' => $this->expected_delivery_date,
            'shipped_at' => $this->shipped_at,
            'delivered_at' => $this->delivered_at,
            'fulfillment_notes' => $this->fulfillment_notes,
            'fulfillment_history' => $this->fulfillment_history ?? [],
            'vendor_bank_code' => $this->when($canViewSensitive, $this->vendor_bank_code),
            'vendor_account_number' => $this->when($canViewSensitive, $this->vendor_account_number),
            'submitted_at' => $this->submitted_at,
            'approved_at' => $this->approved_at,
            'po_issued_at' => $this->po_issued_at,
            'received_at' => $this->received_at,
            'paid_by' => $this->paid_by,
            'paid_at' => $this->paid_at,
            'payment_failure_reason' => $this->payment_failure_reason,
            'reconciled_by' => $this->reconciled_by,
            'reconciled_at' => $this->reconciled_at,
            'cancelled_by' => $this->cancelled_by,
            'cancelled_at' => $this->cancelled_at,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'can' => [
                'view' => $user?->can('view', $this->resource) ?? false,
                'update' => $user?->can('update', $this->resource) ?? false,
                'approve' => $user?->can('approve', $this->resource) ?? false,
                'reject' => $user?->can('reject', $this->resource) ?? false,
                'cancel' => $user?->can('cancel', $this->resource) ?? false,
                'recall' => $user?->can('recall', $this->resource) ?? false,
                'upload_invoice' => $user?->can('uploadInvoice', $this->resource) ?? false,
                'assign_vendor' => $user?->can('assignVendor', $this->resource) ?? false,
                'send_po' => $user?->can('sendPurchaseOrder', $this->resource) ?? false,
                'pay' => $user?->can('pay', $this->resource) ?? false,
            ],
        ];
    }

    public static function statuses(): array
    {
        return Requisition::STATUSES;
    }
}
