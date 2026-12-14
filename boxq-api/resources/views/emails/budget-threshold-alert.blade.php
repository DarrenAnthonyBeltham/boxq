<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <style>
        body { font-family: Arial, sans-serif; color: #1f2937; line-height: 1.6; }
        .alert-hard { color: #dc2626; }
        .alert-soft { color: #d97706; }
        .alert-footer { font-size: 12px; color: #6b7280; }
    </style>
</head>
<body>
    <h2 class="{{ $level === 'hard' ? 'alert-hard' : 'alert-soft' }}">
        {{ $level === 'hard' ? 'Budget Limit Reached (Hard Threshold)' : 'Budget Utilization Warning (Soft Threshold)' }}
    </h2>
    <p>
        The budget for <strong>{{ $budget->department }}</strong>
        @if($budget->category)
            ({{ $budget->category }})
        @endif
        for period <strong>{{ $snapshot['period_key'] ?? 'Current' }}</strong> has reached
        <strong>{{ $snapshot['utilization_pct'] ?? 0 }}%</strong> utilization.
    </p>
    <ul>
        <li><strong>Effective Limit:</strong> ${{ number_format((float) ($snapshot['limit'] ?? 0), 2) }}</li>
        <li><strong>Actual Spent:</strong> ${{ number_format((float) ($snapshot['spent'] ?? 0), 2) }}</li>
        <li><strong>Committed (Pending/Open):</strong> ${{ number_format((float) ($snapshot['committed'] ?? 0), 2) }}</li>
        <li><strong>Remaining Available:</strong> ${{ number_format((float) ($snapshot['remaining'] ?? 0), 2) }}</li>
    </ul>
    <p class="alert-footer">Automated alert from BoxQ Procurement Controls.</p>
</body>
</html>
