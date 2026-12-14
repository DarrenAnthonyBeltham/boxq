<!DOCTYPE html>
<html>
<body style="font-family: Arial, sans-serif; color: #1f2937; line-height: 1.6;">
    <h2>BoxQ Scheduled Analytics Report: {{ $schedule->name }}</h2>
    <p>
        Attached is your scheduled <strong>{{ strtoupper($schedule->format) }}</strong> report
        (frequency: <strong>{{ ucfirst($schedule->frequency) }}</strong>).
    </p>
    <ul>
        <li><strong>Period Spend (USD):</strong> ${{ number_format((float) ($summary['total_spent_this_month_usd'] ?? 0), 2) }}</li>
        <li><strong>Projected Period End:</strong> ${{ number_format((float) ($summary['projected_total_month_spend'] ?? 0), 2) }}</li>
        <li><strong>Transactions:</strong> {{ $summary['request_count'] ?? 0 }}</li>
        <li><strong>Anomalies Flagged:</strong> {{ count((array) ($summary['anomalies'] ?? [])) }}</li>
    </ul>
    <p style="font-size: 12px; color: #6b7280;">Generated automatically by BoxQ Financial Intelligence.</p>
</body>
</html>
