<?php

namespace App\Mail;

use App\Models\PurchaseOrder;
use App\Models\Requisition;
use App\Models\Vendor;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class PurchaseOrderMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public PurchaseOrder $purchaseOrder,
        public Requisition $requisition,
        public Vendor $vendor
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Purchase Order: '.$this->purchaseOrder->po_number);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.purchase-order');
    }

    public function attachments(): array
    {
        return [
            Attachment::fromData(function () {
                return Pdf::loadView('pdf.po', [
                    'requisition' => $this->requisition,
                    'po' => $this->purchaseOrder,
                    'vendor' => $this->vendor,
                ])->output();
            }, $this->purchaseOrder->po_number.'.pdf')->withMime('application/pdf'),
        ];
    }
}
