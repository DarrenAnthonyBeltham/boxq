<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>BoxQ Executive Spend Report</title>
    <style>
        body { font-family: sans-serif; color: #1e293b; font-size: 12px; }
        .header { border-bottom: 2px solid #0f172a; padding-bottom: 10px; margin-bottom: 20px; }
        h1 { margin: 0; font-size: 18px; }
        .kpis { width: 100%; border-collapse: collapse; margin-bottom: 20px; }
        .kpis td { border: 1px solid #e2e8f0; padding: 10px; width: 33%; background: #f8fafc; }
        table.data { width: 100%; border-collapse: collapse; margin-bottom: 18px; }
        table.data th { background: #0f172a; color: #fff; padding: 6px; text-align: left; font-size: 11px; }
        table.data td { border-bottom: 1px solid #e2e8f0; padding: 6px; }
        .right { text-align: right; }
    </style>
</head>
<body>
    <div class="header">
        <h1>BoxQ Financial Intelligence Report</h1>
        <p>
            Period: <strong>{{ $stats['filters']['date_from'] }}</strong> to <strong>{{ $stats['filters']['date_to'] }}</strong>
            | Basis: <strong>{{ strtoupper($stats['filters']['date_basis']) }}</strong>
            | Generated: {{ now()->format('d M Y H:i') }}
        </p>
    </div>

    <table class="kpis">
        <tr>
            <td><strong>Period Spend (USD)</strong><br>${{ number_format($stats['total_spent_this_month_usd'] ?? 0, 2) }}</td>
            <td><strong>Projected Period End</strong><br>${{ number_format($stats['projected_total_month_spend'] ?? 0, 2) }}</td>
            <td><strong>Avg Cycle Time</strong><br>{{ $stats['avg_cycle_time_days'] ?? 0 }} Days ({{ $stats['request_count'] ?? 0 }} reqs)</td>
        </tr>
    </table>

    <h3>Department Spend Breakdown</h3>
    <table class="data">
        <thead><tr><th>Department</th><th class="right">Spend (USD)</th></tr></thead>
        <tbody>
            @forelse(($stats['spending_by_department'] ?? []) as $dept => $val)
                <tr><td>{{ $dept }}</td><td class="right">${{ number_format($val, 2) }}</td></tr>
            @empty
                <tr><td colspan="2">No spend in selected period.</td></tr>
            @endforelse
        </tbody>
    </table>

    <h3>Top Vendors</h3>
    <table class="data">
        <thead><tr><th>Vendor</th><th class="right">Spend (USD)</th></tr></thead>
        <tbody>
            @forelse(($stats['vendor_analysis'] ?? []) as $vendor => $val)
                <tr><td>{{ $vendor }}</td><td class="right">${{ number_format($val, 2) }}</td></tr>
            @empty
                <tr><td colspan="2">No vendor spend in selected period.</td></tr>
            @endforelse
        </tbody>
    </table>

    @if(!empty($stats['anomalies']))
    <h3>Detected Anomalies ({{ count($stats['anomalies']) }})</h3>
    <table class="data">
        <thead><tr><th>Severity</th><th>Type</th><th>Description</th></tr></thead>
        <tbody>
            @foreach($stats['anomalies'] as $a)
                <tr>
                    <td>{{ strtoupper($a['severity'] ?? 'MEDIUM') }}</td>
                    <td>{{ $a['type'] ?? '' }}</td>
                    <td>{{ $a['description'] ?? '' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    @endif
</body>
</html>
