<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Remittance Advice</title>
    <style>
        body { font-family: sans-serif; color: #222; font-size: 13px; }
        .header { border-bottom: 2px solid #1e2329; padding-bottom: 12px; margin-bottom: 24px; }
        .header h1 { margin: 0; font-size: 20px; }
        table { width: 100%; border-collapse: collapse; margin-top: 16px; }
        th, td { padding: 8px; border-bottom: 1px solid #ddd; text-align: left; }
        th { background: #f8fafc; }
        .amount { font-size: 18px; font-weight: bold; color: #0d6efd; }
    </style>
</head>
<body>
    <div class="header">
        <h1>REMITTANCE ADVICE</h1>
        <p>
            <strong>Reference:</strong> {{ $payment->external_id }}<br>
            <strong>Date Paid:</strong> {{ optional($payment->paid_at ?? $payment->created_at)->format('d M Y H:i') }}<br>
            <strong>Status:</strong> {{ strtoupper((string) $payment->status) }}
        </p>
    </div>

    <p>
        <strong>Payee:</strong> {{ $payment->account_name ?? 'Vendor' }}<br>
        <strong>Bank:</strong> {{ $payment->bank_code ?? 'N/A' }} — {{ $payment->account_number ?? 'N/A' }}<br>
        <strong>Method:</strong> {{ strtoupper((string) ($payment->payment_method ?? $payment->provider ?? 'TRANSFER')) }}
    </p>

    <table>
        <thead>
            <tr>
                <th>Invoice / Requisition</th>
                <th>Currency</th>
                <th>Amount Remitted</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td>
                    {{ $invoice?->invoice_number ?? ('REQ-'.strtoupper(substr((string) $payment->requisition_id, -8))) }}
                </td>
                <td>{{ $payment->currency ?? 'IDR' }}</td>
                <td class="amount">{{ $payment->currency === 'USD' ? '$' : 'Rp' }}{{ number_format((float) $payment->amount, 2) }}</td>
            </tr>
        </tbody>
    </table>
</body>
</html>
