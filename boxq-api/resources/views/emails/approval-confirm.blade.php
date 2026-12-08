<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="referrer" content="no-referrer">
    <title>Confirm Approval</title>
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
                <h2 style="margin-top: 0; color: #1e293b; font-size: 20px;">
                    Confirm {{ $action === 'approve' ? 'Approval' : 'Rejection' }}
                </h2>
                <p style="color: #475569; font-size: 16px; line-height: 1.5;">
                    You are about to {{ $action === 'approve' ? 'approve' : 'reject' }} the following request. This action cannot be undone.
                </p>

                <table width="100%" cellpadding="0" cellspacing="0" role="presentation" style="background-color: #f1f5f9; border-radius: 8px; margin: 20px 0;">
                    <tr>
                        <td style="padding: 20px;">
                            <p style="margin: 0 0 10px 0; color: #334155; font-size: 15px;"><strong>Requester:</strong> {{ $requisition->requester }}</p>
                            <p style="margin: 0 0 10px 0; color: #334155; font-size: 15px;"><strong>Department:</strong> {{ $requisition->department }}</p>
                            <p style="margin: 0 0 10px 0; color: #334155; font-size: 15px;"><strong>Approval Stage:</strong> {{ $requisition->approval_stage }}</p>
                            <p style="margin: 0; color: #334155; font-size: 15px;"><strong>Total Cost:</strong> {{ $requisition->currency === 'USD' ? '$' : 'Rp' }}{{ number_format((float) $requisition->total_price, 2) }}</p>
                        </td>
                    </tr>
                </table>

                <form method="POST" action="{{ rtrim(config('app.url'), '/') }}/api/requisitions/{{ $requisition->getKey() }}/email-approval">
                    @csrf
                    <input type="hidden" name="token" value="{{ $token }}">
                    <input type="hidden" name="action" value="{{ $action }}">

                    @if($action === 'reject')
                        <label style="display: block; color: #334155; font-size: 14px; font-weight: bold; margin-bottom: 8px;">Reason for rejection</label>
                        <textarea name="reason" rows="3" required style="width: 100%; box-sizing: border-box; border: 1px solid #cbd5e1; border-radius: 6px; padding: 10px; font-family: inherit; margin-bottom: 16px;"></textarea>
                    @endif

                    <button type="submit" style="display: inline-block; width: 100%; border: 0; cursor: pointer; background-color: {{ $action === 'approve' ? '#16a34a' : '#dc2626' }}; color: #ffffff; font-weight: bold; font-size: 16px; padding: 14px 32px; border-radius: 6px;">
                        Confirm {{ $action === 'approve' ? 'Approval' : 'Rejection' }}
                    </button>
                </form>

                <p style="color: #94a3b8; font-size: 13px; margin-top: 24px; text-align: center;">
                    If you did not expect this email, you can safely ignore it.
                </p>
            </td>
        </tr>
    </table>
</body>
</html>
