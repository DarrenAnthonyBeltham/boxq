<?php

namespace App\Services;

use App\Models\PurchaseOrder;
use App\Models\Requisition;
use App\Models\User;
use App\Models\Vendor;
use Barryvdh\DomPDF\Facade\Pdf;
use DomainException;
use Illuminate\Support\Facades\Storage;

class PurchaseOrderService
{
    public function __construct(private readonly DocumentNumberService $numbers)
    {
    }

    public function create(Requisition $requisition, Vendor $vendor, User $actor): PurchaseOrder
    {
        if (! in_array($requisition->status, [Requisition::STATUS_APPROVED], true)) {
            throw new DomainException('A purchase order can only be generated for an approved requisition.');
        }

        if ($vendor->is_active === false) {
            throw new DomainException('The selected vendor is inactive.');
        }

        if (PurchaseOrder::query()->where('requisition_id', (string) $requisition->getKey())->exists()) {
            throw new DomainException('A purchase order already exists for this requisition.');
        }

        $poNumber = $this->numbers->next('purchase_order', 'PO');

        $po = new PurchaseOrder([
            'po_number' => $poNumber,
            'requisition_id' => (string) $requisition->getKey(),
            'vendor_id' => (string) $vendor->getKey(),
            'vendor_name' => $vendor->name,
            'department' => $requisition->department,
            'currency' => $requisition->currency,
            'status' => 'Generated',
            'total_amount' => (float) $requisition->total_price,
        ]);

        $pdf = Pdf::loadView('pdf.po', [
            'requisition' => $requisition,
            'po' => (object) [
                'po_number' => $poNumber,
                'created_at' => now(),
                'total_amount' => (float) $requisition->total_price,
            ],
            'vendor' => (object) [
                'name' => $vendor->name,
                'address' => $vendor->address ?: 'N/A',
                'email' => $vendor->email ?: 'N/A',
                'tax_id' => $vendor->tax_id ?: 'N/A',
                'payment_terms' => $vendor->payment_terms ?: 'N/A',
            ],
        ]);

        $path = 'pos/'.$poNumber.'.pdf';
        Storage::disk(config('boxq.attachments.disk'))->put($path, $pdf->output());

        $po->pdf_path = $path;
        $po->save();

        $requisition->vendor_account_name = $vendor->name;
        $requisition->vendor_email = $vendor->email;
        $requisition->vendor_address = $vendor->address;
        $requisition->vendor_tax_id = $vendor->tax_id;
        $requisition->vendor_payment_terms = $vendor->payment_terms;
        $requisition->status = Requisition::STATUS_PO_CREATED;
        $requisition->save();

        return $po;
    }
}
