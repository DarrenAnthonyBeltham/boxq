<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Approval Result</title>
</head>
<body style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; background-color: #f8fafc; margin: 0; padding: 40px 20px;">
    <table width="100%" cellpadding="0" cellspacing="0" role="presentation" style="max-width: 600px; margin: 0 auto; background-color: #ffffff; border-radius: 12px; box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1); overflow: hidden;">
        <tr>
            <td style="background-color: #0f172a; padding: 24px 32px; text-align: center;">
                <h1 style="color: #ffffff; margin: 0; font-size: 24px; font-weight: bold; letter-spacing: 1px;">BoxQ Procurement</h1>
            </td>
        </tr>
        <tr>
            <td style="padding: 40px 32px; text-align: center;">
                <div style="width: 64px; height: 64px; border-radius: 50%; margin: 0 auto 24px; line-height: 64px; background-color: {{ $success ? '#dcfce7' : '#fee2e2' }}; color: {{ $success ? '#16a34a' : '#dc2626' }}; font-size: 14px; font-weight: bold; letter-spacing: 1px;">
                    {{ $success ? 'OK' : 'X' }}
                </div>
                <h2 style="margin: 0 0 12px; color: #1e293b; font-size: 22px;">{{ $success ? 'Action Completed' : 'Action Failed' }}</h2>
                <p style="color: #475569; font-size: 16px; line-height: 1.5; margin: 0 0 24px;">{{ $message }}</p>
                <a href="{{ rtrim(config('boxq.frontend_url'), '/') }}" style="display: inline-block; background-color: #0f172a; color: #ffffff !important; text-decoration: none; font-weight: bold; font-size: 15px; padding: 12px 28px; border-radius: 6px;">
                    Open BoxQ
                </a>
            </td>
        </tr>
    </table>
</body>
</html>
