<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
</head>
<body style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; background-color: #f8fafc; margin: 0; padding: 40px 20px;">
    <table width="100%" cellpadding="0" cellspacing="0" role="presentation" style="max-width: 600px; margin: 0 auto; background-color: #ffffff; border-radius: 12px; box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1); overflow: hidden;">
        <tr>
            <td style="background-color: #0f172a; padding: 24px 32px; text-align: center;">
                <h1 style="color: #ffffff; margin: 0; font-size: 24px; font-weight: bold; letter-spacing: 1px;">BoxQ Procurement</h1>
            </td>
        </tr>
        <tr>
            <td style="padding: 32px;">
                <h2 style="margin-top: 0; color: #1e293b; font-size: 20px;">Purchase Order {{ $purchaseOrder->po_number }}</h2>
                <p style="color: #475569; font-size: 16px; line-height: 1.5;">Dear {{ $vendor->name }},</p>
                <p style="color: #475569; font-size: 16px; line-height: 1.5; margin-bottom: 24px;">
                    Please find attached our purchase order {{ $purchaseOrder->po_number }}. Kindly confirm receipt and proceed with fulfilment according to the agreed terms.
                </p>
                <table width="100%" cellpadding="0" cellspacing="0" role="presentation" style="background-color: #f1f5f9; border-radius: 8px;">
                    <tr>
                        <td style="padding: 20px;">
                            <p style="margin: 0 0 10px 0; color: #334155; font-size: 15px;"><strong>Department:</strong> {{ $requisition->department }}</p>
                            <p style="margin: 0 0 10px 0; color: #334155; font-size: 15px;"><strong>Total Amount:</strong> {{ $requisition->currency === 'USD' ? '$' : 'Rp' }}{{ number_format((float) $purchaseOrder->total_amount, 2) }}</p>
                            <p style="margin: 0; color: #334155; font-size: 15px;"><strong>Payment Terms:</strong> {{ $vendor->payment_terms ?: 'N/A' }}</p>
                        </td>
                    </tr>
                </table>
                <p style="color: #475569; font-size: 16px; line-height: 1.5; margin-top: 24px;">Best regards,<br>Procurement Department</p>
            </td>
        </tr>
    </table>
</body>
</html>
