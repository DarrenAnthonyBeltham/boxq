<?php

namespace App\Services;

use App\Models\IntegrationConnection;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Vendor;

class ErpSyncService
{
    /**
     * Transform BoxQ bill/invoice into target ERP payload format (Xero, QuickBooks, Accurate, Odoo, SAP).
     *
     * @return array<string, mixed>
     */
    public function mapInvoicePayload(string $provider, Invoice $invoice): array
    {
        return match ($provider) {
            'xero' => [
                'Type' => 'ACCPAY',
                'Contact' => ['Name' => $invoice->vendor_name],
                'InvoiceNumber' => $invoice->invoice_number,
                'Date' => $invoice->issue_date?->toDateString(),
                'DueDate' => $invoice->due_date?->toDateString(),
                'CurrencyCode' => $invoice->currency,
                'Total' => (float) $invoice->total_amount,
                'Status' => 'AUTHORISED',
            ],
            'quickbooks' => [
                'DocNumber' => $invoice->invoice_number,
                'TxnDate' => $invoice->issue_date?->toDateString(),
                'DueDate' => $invoice->due_date?->toDateString(),
                'TotalAmt' => (float) $invoice->total_amount,
                'VendorRef' => ['name' => $invoice->vendor_name],
                'CurrencyRef' => ['value' => $invoice->currency],
            ],
            'accurate' => [
                'number' => $invoice->invoice_number,
                'transDate' => $invoice->issue_date?->format('d/m/Y'),
                'vendorNo' => (string) $invoice->vendor_id,
                'currencyCode' => $invoice->currency,
                'totalAmount' => (float) $invoice->total_amount,
            ],
            'odoo' => [
                'move_type' => 'in_invoice',
                'ref' => $invoice->invoice_number,
                'invoice_date' => $invoice->issue_date?->toDateString(),
                'invoice_date_due' => $invoice->due_date?->toDateString(),
                'amount_total' => (float) $invoice->total_amount,
            ],
            'sap' => [
                'DocType' => 'dDocument_Items',
                'NumAtCard' => $invoice->invoice_number,
                'DocDate' => $invoice->issue_date?->toDateString(),
                'DocDueDate' => $invoice->due_date?->toDateString(),
                'DocCurrency' => $invoice->currency,
                'DocTotal' => (float) $invoice->total_amount,
            ],
            default => [
                'invoice_number' => $invoice->invoice_number,
                'vendor_name' => $invoice->vendor_name,
                'total_amount' => (float) $invoice->total_amount,
            ],
        };
    }

    /**
     * Prepare and record an ERP sync run summary across vendors, payable invoices, and completed payments.
     *
     * @return array<string, mixed>
     */
    public function sync(IntegrationConnection $connection): array
    {
        $vendorsCount = Vendor::query()->where('is_active', '!=', false)->count();
        $invoices = Invoice::query()
            ->whereIn('status', [Invoice::STATUS_APPROVED_FOR_PAYMENT, Invoice::STATUS_PAID])
            ->limit(100)
            ->get();
        $paymentsCount = Payment::query()
            ->whereIn('status', [Payment::STATUS_COMPLETED, Payment::STATUS_RECONCILED])
            ->count();

        $sampleMapped = $invoices->take(3)->map(
            fn (Invoice $inv) => $this->mapInvoicePayload((string) $connection->provider, $inv)
        )->values()->all();

        $summary = [
            'provider' => $connection->provider,
            'synced_at' => now()->toISOString(),
            'vendors_staged' => $vendorsCount,
            'bills_staged' => $invoices->count(),
            'payments_staged' => $paymentsCount,
            'sample_payloads' => $sampleMapped,
        ];

        $connection->last_synced_at = now();
        $connection->last_sync_summary = $summary;
        $connection->save();

        return $summary;
    }
}
