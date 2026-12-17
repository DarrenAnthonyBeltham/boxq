<?php

namespace App\Services;

use App\Mail\ScheduledReportMail;
use App\Models\Requisition;
use App\Models\ScheduledReport;
use App\Support\AnalyticsFilter;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class ScheduledReportDispatcher
{
    public function __construct(private readonly AnalyticsService $analytics) {}

    /**
     * Generate report payload & attachment and email every configured recipient.
     *
     * @return array{sent_to: int, failed: int, filename: string}
     */
    public function dispatch(ScheduledReport $schedule): array
    {
        $filters = is_array($schedule->filters) ? $schedule->filters : [];
        $fakeRequest = Request::create('/api/analytics/dashboard', 'GET', $filters);
        $filter = AnalyticsFilter::fromRequest($fakeRequest);

        $stats = $this->analytics->getDashboardStats($filter);
        $format = strtolower((string) ($schedule->format ?: 'pdf'));
        [$bytes, $filename, $mime] = $this->buildAttachment($format, $filter, $stats);

        $recipients = array_values(array_filter(array_map('trim', (array) ($schedule->recipients ?? []))));
        $sent = 0;
        $failed = 0;

        foreach ($recipients as $email) {
            if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $failed++;

                continue;
            }

            try {
                Mail::to($email)->send(new ScheduledReportMail($schedule, $stats, $bytes, $filename, $mime));
                $sent++;
            } catch (Throwable $e) {
                $failed++;
                Log::error('Failed to send scheduled analytics report.', [
                    'schedule_id' => (string) $schedule->getKey(),
                    'recipient' => $email,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $schedule->last_sent_at = now();
        $schedule->next_run_at = match ($schedule->frequency) {
            'daily' => now()->addDay()->startOfDay()->addHours(8),
            'weekly' => now()->addWeek()->startOfDay()->addHours(8),
            default => now()->addMonth()->startOfMonth()->addHours(8),
        };
        $schedule->save();

        return [
            'sent_to' => $sent,
            'failed' => $failed,
            'filename' => $filename,
        ];
    }

    /**
     * @param  array<string, mixed>  $stats
     * @return array{0: string, 1: string, 2: string}
     */
    private function buildAttachment(string $format, AnalyticsFilter $filter, array $stats): array
    {
        $stamp = $filter->dateFrom->format('Ymd').'_'.$filter->dateTo->format('Ymd');

        if ($format === 'pdf') {
            $pdf = Pdf::loadView('pdf.analytics-report', ['stats' => $stats]);

            return [$pdf->output(), "boxq_report_{$stamp}.pdf", 'application/pdf'];
        }

        $rowsQuery = Requisition::query()
            ->whereBetween('created_at', [$filter->dateFrom, $filter->dateTo]);

        if ($filter->departments !== []) {
            $rowsQuery->whereIn('department', $filter->departments);
        }
        if ($filter->statuses !== []) {
            $rowsQuery->whereIn('status', $filter->statuses);
        }
        if ($filter->currencies !== []) {
            $rowsQuery->whereIn('currency', $filter->currencies);
        }
        if ($filter->categories !== []) {
            $rowsQuery->whereIn('category', $filter->categories);
        }

        $rows = $rowsQuery
            ->orderBy('created_at', 'desc')
            ->limit(1000)
            ->get();

        $csvSafe = static function (string $val): string {
            return ($val !== '' && in_array($val[0], ['=', '+', '-', '@', "\t", "\r"], true))
                ? "'".$val
                : $val;
        };

        if ($format === 'excel' || $format === 'xlsx') {
            $xml = '<?xml version="1.0" encoding="UTF-8"?>'
                .'<Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet" xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet">'
                .'<Worksheet ss:Name="Spend"><Table>'
                .'<Row><Cell><Data ss:Type="String">ID</Data></Cell><Cell><Data ss:Type="String">Department</Data></Cell><Cell><Data ss:Type="String">Vendor</Data></Cell><Cell><Data ss:Type="String">Status</Data></Cell><Cell><Data ss:Type="String">USD</Data></Cell></Row>';

            foreach ($rows as $r) {
                $xml .= '<Row>'
                    .'<Cell><Data ss:Type="String">'.htmlspecialchars($csvSafe((string) $r->getKey()), ENT_XML1).'</Data></Cell>'
                    .'<Cell><Data ss:Type="String">'.htmlspecialchars($csvSafe((string) $r->department), ENT_XML1).'</Data></Cell>'
                    .'<Cell><Data ss:Type="String">'.htmlspecialchars($csvSafe((string) ($r->vendor_account_name ?? '')), ENT_XML1).'</Data></Cell>'
                    .'<Cell><Data ss:Type="String">'.htmlspecialchars($csvSafe((string) $r->status), ENT_XML1).'</Data></Cell>'
                    .'<Cell><Data ss:Type="Number">'.$r->baseAmountUsd().'</Data></Cell>'
                    .'</Row>';
            }

            $xml .= '</Table></Worksheet></Workbook>';

            return [$xml, "boxq_report_{$stamp}.xls", 'application/vnd.ms-excel'];
        }

        $stream = fopen('php://temp', 'r+');
        fputcsv($stream, ['ID', 'Requester', 'Department', 'Category', 'Vendor', 'Status', 'Currency', 'Total', 'USD']);
        foreach ($rows as $r) {
            fputcsv($stream, [
                $csvSafe((string) $r->getKey()),
                $csvSafe((string) $r->requester),
                $csvSafe((string) $r->department),
                $csvSafe((string) ($r->category ?? 'General')),
                $csvSafe((string) ($r->vendor_account_name ?? '')),
                $csvSafe((string) $r->status),
                $csvSafe((string) $r->currency),
                (string) $r->total_price,
                (string) $r->baseAmountUsd(),
            ]);
        }
        rewind($stream);
        $csv = (string) stream_get_contents($stream);
        fclose($stream);

        return [$csv, "boxq_report_{$stamp}.csv", 'text/csv'];
    }
}
