<?php

namespace App\Http\Controllers;

use App\Http\Resources\AuditLogResource;
use App\Models\AuditLog;
use App\Models\Requisition;
use App\Models\SavedAnalyticsView;
use App\Models\ScheduledReport;
use App\Services\AnalyticsReportsService;
use App\Services\AnalyticsService;
use App\Support\AnalyticsFilter;
use Barryvdh\DomPDF\Facade\Pdf;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AnalyticsController extends Controller
{
    public function __construct(
        private readonly AnalyticsService $analyticsService,
        private readonly AnalyticsReportsService $reportsService
    ) {}

    public function dashboard(Request $request)
    {
        $this->authorize('viewAny', Requisition::class);

        $user = $request->user();
        if (! $user->isAdmin() && ! $user->isFinance() && ! $user->isManager() && ! $user->isVp() && ! $user->hasPermission('analytics.view')) {
            return response()->json(['message' => 'Analytics are restricted to managers, VPs, finance, and admins.'], 403);
        }

        $filter = $this->scopedFilter($request);

        return response()->json($this->analyticsService->getDashboardStats($filter));
    }

    public function drilldown(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->isAdmin() && ! $user->isFinance() && ! $user->isManager() && ! $user->isVp() && ! $user->hasPermission('analytics.view')) {
            return response()->json(['message' => 'Unauthorized.'], 403);
        }

        $validated = $request->validate([
            'dimension' => ['required', 'string', 'in:department,vendor,category,item,status'],
            'value' => ['required', 'string', 'max:255'],
        ]);

        $filter = $this->scopedFilter($request);

        return response()->json(
            $this->analyticsService->drilldown(
                $filter,
                (string) $validated['dimension'],
                (string) $validated['value'],
                min(max((int) $request->input('per_page', 15), 1), 100)
            )
        );
    }

    public function report(Request $request, string $slug): JsonResponse
    {
        $user = $request->user();
        if (! $user->isAdmin() && ! $user->isFinance() && ! $user->isManager() && ! $user->isVp() && ! $user->hasPermission('analytics.view')) {
            return response()->json(['message' => 'Unauthorized.'], 403);
        }

        $filter = $this->scopedFilter($request);

        try {
            return response()->json($this->reportsService->run($slug, $filter));
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }
    }

    public function auditLogs(Request $request, Requisition $requisition)
    {
        if ($request->user()->isVendor()) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $this->authorize('view', $requisition);

        return AuditLogResource::collection(
            AuditLog::query()
                ->where('requisition_id', (string) $requisition->getKey())
                ->orderBy('created_at', 'desc')
                ->get()
        )->resolve();
    }

    public function exportCsv(Request $request)
    {
        $user = $request->user();
        if (! $user->isAdmin() && ! $user->isFinance() && ! $user->isVp() && ! $user->hasPermission('analytics.export')) {
            return response()->json(['message' => 'Only finance, VPs, and admins can export financial data.'], 403);
        }

        $format = strtolower((string) $request->input('format', 'csv'));
        $filter = AnalyticsFilter::fromRequest($request);

        if ($format === 'pdf') {
            $stats = $this->analyticsService->getDashboardStats($filter);
            $pdf = Pdf::loadView('pdf.analytics-report', ['stats' => $stats]);

            return response()->streamDownload(function () use ($pdf) {
                echo $pdf->output();
            }, 'boxq_analytics_'.$filter->dateFrom->format('Ymd').'_'.$filter->dateTo->format('Ymd').'.pdf', [
                'Content-Type' => 'application/pdf',
            ]);
        }

        $query = Requisition::query()
            ->whereBetween('created_at', [$filter->dateFrom, $filter->dateTo])
            ->orderBy('created_at', 'desc');

        if ($filter->departments !== []) {
            $query->whereIn('department', $filter->departments);
        }
        if ($filter->statuses !== []) {
            $query->whereIn('status', $filter->statuses);
        }
        if ($filter->currencies !== []) {
            $query->whereIn('currency', $filter->currencies);
        }
        if ($filter->categories !== []) {
            $query->whereIn('category', $filter->categories);
        }

        if ($format === 'excel' || $format === 'xlsx') {
            $filename = 'boxq_financial_export_'.$filter->dateFrom->format('Ymd').'.xls';

            return response()->streamDownload(function () use ($query) {
                echo '<?xml version="1.0" encoding="UTF-8"?>';
                echo '<Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet" xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet">';
                echo '<Worksheet ss:Name="Spend Transactions"><Table>';
                $cols = ['ID', 'Requester', 'Department', 'Category', 'Vendor', 'Status', 'Currency', 'Total Price', 'USD Equivalent', 'Amount Paid (IDR)', 'Created At', 'Approved At', 'Paid At'];
                echo '<Row>';
                foreach ($cols as $col) {
                    echo '<Cell><Data ss:Type="String">'.htmlspecialchars($col, ENT_XML1).'</Data></Cell>';
                }
                echo '</Row>';

                $query->chunk(500, function ($requisitions) {
                    foreach ($requisitions as $r) {
                        $row = [
                            (string) $r->getKey(),
                            (string) $r->requester,
                            (string) $r->department,
                            (string) ($r->category ?? 'General'),
                            (string) ($r->vendor_account_name ?? ''),
                            (string) $r->status,
                            (string) $r->currency,
                            (string) $r->total_price,
                            (string) $r->baseAmountUsd(),
                            (string) ($r->amount_paid ?? 0),
                            (string) $r->created_at,
                            (string) ($r->approved_at ?? ''),
                            (string) ($r->paid_at ?? ''),
                        ];
                        echo '<Row>';
                        foreach ($row as $idx => $cell) {
                            $type = in_array($idx, [7, 8, 9], true) ? 'Number' : 'String';
                            echo '<Cell><Data ss:Type="'.$type.'">'.htmlspecialchars($cell, ENT_XML1).'</Data></Cell>';
                        }
                        echo '</Row>';
                    }
                });

                echo '</Table></Worksheet></Workbook>';
            }, $filename, ['Content-Type' => 'application/vnd.ms-excel; charset=UTF-8']);
        }

        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="boxq_financial_export.csv"',
        ];

        return response()->stream(function () use ($query) {
            $file = fopen('php://output', 'w');

            fputcsv($file, [
                'ID', 'Requester', 'Department', 'Category', 'Vendor', 'Status', 'Currency', 'Total Price',
                'Exchange Rate', 'USD Equivalent', 'Amount Paid (IDR)', 'Created At', 'Approved At', 'Paid At',
            ]);

            $query->chunk(500, function ($requisitions) use ($file) {
                foreach ($requisitions as $requisition) {
                    fputcsv($file, array_map([$this, 'csvSafe'], [
                        (string) $requisition->getKey(),
                        $requisition->requester,
                        $requisition->department,
                        $requisition->category ?? 'General',
                        $requisition->vendor_account_name ?? '',
                        $requisition->status,
                        $requisition->currency,
                        $requisition->total_price,
                        $requisition->exchange_rate,
                        $requisition->baseAmountUsd(),
                        $requisition->amount_paid ?? 0,
                        $requisition->created_at,
                        $requisition->approved_at,
                        $requisition->paid_at,
                    ]));
                }
            });

            fclose($file);
        }, 200, $headers);
    }

    public function listViews(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->isAdmin() && ! $user->isFinance() && ! $user->isManager() && ! $user->isVp() && ! $user->hasPermission('analytics.view')) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $userId = (string) $user->getKey();
        $views = SavedAnalyticsView::query()
            ->where(function ($q) use ($userId) {
                $q->where('user_id', $userId)->orWhere('is_shared', true);
            })
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json($views);
    }

    public function storeView(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->isAdmin() && ! $user->isFinance() && ! $user->isManager() && ! $user->isVp() && ! $user->hasPermission('analytics.view')) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'report_type' => ['nullable', 'string', 'max:80'],
            'is_shared' => ['nullable', 'boolean'],
            'filters' => ['required', 'array'],
        ]);

        $view = SavedAnalyticsView::create([
            'user_id' => (string) $user->getKey(),
            'user_name' => $user->name,
            'name' => strip_tags((string) $validated['name']),
            'report_type' => (string) ($validated['report_type'] ?? 'dashboard'),
            'is_shared' => ($user->isAdmin() || $user->isFinance() || $user->isVp()) && (bool) ($validated['is_shared'] ?? false),
            'filters' => $validated['filters'],
        ]);

        return response()->json($view, 201);
    }

    private function scopedFilter(Request $request): AnalyticsFilter
    {
        $filter = AnalyticsFilter::fromRequest($request);
        $user = $request->user();

        if ($user->isManager() && ! $user->isAdmin() && ! $user->isFinance() && ! $user->isVp()) {
            $allowedDepts = array_values(array_unique(array_filter(array_merge([$user->department], $user->delegatedDepartments()))));
            $requested = $filter->departments !== []
                ? array_values(array_intersect($filter->departments, $allowedDepts))
                : $allowedDepts;

            return new AnalyticsFilter(
                dateFrom: $filter->dateFrom,
                dateTo: $filter->dateTo,
                dateBasis: $filter->dateBasis,
                compareMode: $filter->compareMode,
                departments: $requested !== [] ? $requested : $allowedDepts,
                vendors: $filter->vendors,
                categories: $filter->categories,
                statuses: $filter->statuses,
                currencies: $filter->currencies,
            );
        }

        return $filter;
    }

    private function csvSafe(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$value;
        }

        return $value;
    }

    public function deleteView(Request $request, SavedAnalyticsView $view): JsonResponse
    {
        if ((string) $view->user_id !== (string) $request->user()->getKey() && ! $request->user()->isAdmin()) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $view->delete();

        return response()->json(null, 204);
    }

    public function listScheduledReports(Request $request): JsonResponse
    {
        $user = $request->user();
        $q = ScheduledReport::query()->orderBy('created_at', 'desc');
        if (! $user->isAdmin()) {
            $q->where('user_id', (string) $user->getKey());
        }

        return response()->json($q->get());
    }

    public function storeScheduledReport(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->isAdmin() && ! $user->isFinance() && ! $user->isVp()) {
            return response()->json(['message' => 'Only finance, VPs, and admins can schedule reports.'], 403);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'report_type' => ['required', 'string', 'max:80'],
            'format' => ['required', 'string', 'in:csv,excel,pdf'],
            'frequency' => ['required', 'string', 'in:daily,weekly,monthly'],
            'recipients' => ['required', 'array', 'min:1'],
            'recipients.*' => ['required', 'email'],
            'filters' => ['nullable', 'array'],
        ]);

        $nextRun = match ($validated['frequency']) {
            'daily' => now()->addDay()->startOfDay()->addHours(8),
            'weekly' => now()->next('Monday')->startOfDay()->addHours(8),
            default => now()->addMonth()->startOfMonth()->addHours(8),
        };

        $schedule = ScheduledReport::create([
            'user_id' => (string) $user->getKey(),
            'user_name' => $user->name,
            'name' => strip_tags((string) $validated['name']),
            'report_type' => $validated['report_type'],
            'format' => $validated['format'],
            'frequency' => $validated['frequency'],
            'recipients' => array_values(array_unique($validated['recipients'])),
            'filters' => $validated['filters'] ?? [],
            'is_active' => true,
            'next_run_at' => $nextRun,
        ]);

        return response()->json($schedule, 201);
    }

    public function deleteScheduledReport(Request $request, ScheduledReport $scheduledReport): JsonResponse
    {
        if ((string) $scheduledReport->user_id !== (string) $request->user()->getKey() && ! $request->user()->isAdmin()) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $scheduledReport->delete();

        return response()->json(null, 204);
    }
}
