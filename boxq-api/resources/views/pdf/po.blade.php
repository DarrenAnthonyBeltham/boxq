<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>{{ $po->po_number }}</title>
    <style>
        body { font-family: sans-serif; color: #333; font-size: 13px; }
        .header { text-align: right; margin-bottom: 30px; }
        .header h1 { margin: 0; color: #1e2329; }
        .details-table, .items-table { width: 100%; border-collapse: collapse; margin-bottom: 24px; }
        .details-table td { vertical-align: top; width: 50%; }
        .items-table th { background: #f8fafc; border-bottom: 2px solid #ddd; padding: 8px; text-align: left; }
        .items-table td { border-bottom: 1px solid #ddd; padding: 8px; }
        .total-row { font-weight: bold; font-size: 1.15em; }
        .signature-box { border: 1px solid #cbd5e1; background: #f8fafc; padding: 12px; margin-top: 24px; }
    </style>
</head>
<body>
    <div class="header">
        <h1>PURCHASE ORDER</h1>
        <p>
            <strong>PO Number:</strong> {{ $po->po_number }} (v{{ $po->version ?? 1 }})<br>
            <strong>Status:</strong> {{ $po->status ?? 'Generated' }}<br>
            <strong>Date:</strong> {{ \Carbon\Carbon::parse($po->created_at ?? now())->format('d M Y') }}
        </p>
    </div>

    <table class="details-table">
        <tr>
            <td>
                <strong>Billed To:</strong><br>
                BoxQ Technologies<br>
                Procurement Department
                @if(!empty($po->shipping_address))
                    <br><strong>Ship To:</strong> {{ $po->shipping_address }}
                @endif
            </td>
            <td>
                <strong>Vendor:</strong><br>
                {{ $vendor->name }}<br>
                {{ $vendor->address }}<br>
                Email: {{ $vendor->email }}<br>
                Tax ID: {{ $vendor->tax_id }}<br>
                Terms: {{ $vendor->payment_terms }}
            </td>
        </tr>
    </table>

    @php
        $lineItems = !empty($po->items) && is_array($po->items) ? $po->items : ($requisition->items ?? []);
        $currencySymbol = ($requisition->currency ?? 'USD') === 'USD' ? '$' : 'Rp';
    @endphp

    <table class="items-table">
        <thead>
            <tr>
                <th>Item Description</th>
                <th>Qty</th>
                <th>Unit Price</th>
                <th>Total</th>
            </tr>
        </thead>
        <tbody>
            @foreach($lineItems as $item)
            @php $unitPrice = $item['unit_price'] ?? $item['price'] ?? 0; @endphp
            <tr>
                <td>{{ $item['name'] }}</td>
                <td>{{ $item['qty'] }}</td>
                <td>{{ $currencySymbol }}{{ number_format($unitPrice, 2) }}</td>
                <td>{{ $currencySymbol }}{{ number_format($unitPrice * $item['qty'], 2) }}</td>
            </tr>
            @endforeach
            <tr class="total-row">
                <td colspan="3" style="text-align: right;">Grand Total:</td>
                <td>{{ $currencySymbol }}{{ number_format($po->total_amount, 2) }}</td>
            </tr>
        </tbody>
    </table>

    @if(!empty($po->vendor_signature) && is_array($po->vendor_signature))
    <div class="signature-box">
        <strong>Electronic Acceptance &amp; E-Signature Proof</strong><br>
        Signed By: {{ $po->vendor_signature['signer_name'] ?? 'Vendor' }}
        @if(!empty($po->vendor_signature['signer_title']))
            ({{ $po->vendor_signature['signer_title'] }})
        @endif
        <br>
        Signed At: {{ $po->vendor_signature['signed_at'] ?? '' }} | IP: {{ $po->vendor_signature['ip_address'] ?? 'N/A' }}<br>
        Document SHA-256: <span style="font-family: monospace; font-size: 10px;">{{ $po->vendor_signature['document_hash_sha256'] ?? '' }}</span>
    </div>
    @endif
</body>
</html>
