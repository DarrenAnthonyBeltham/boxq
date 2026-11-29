<?php

namespace App\Http\Controllers;

use App\Http\Resources\AuditLogResource;
use App\Models\AuditLog;
use App\Models\Requisition;
use App\Services\AnalyticsService;
use Illuminate\Http\Request;

class AnalyticsController extends Controller
{
    public function __construct(private readonly AnalyticsService $analyticsService)
    {
    }

    public function dashboard(Request $request)
    {
        $this->authorize('viewAny', Requisition::class);

        $user = $request->user();

        if (! $user->isAdmin() && ! $user->isFinance() && ! $user->isManager()) {
            return response()->json(['message' => 'Analytics are restricted to managers, finance, and admins.'], 403);
        }

        return response()->json($this->analyticsService->getDashboardStats());
    }

    public function auditLogs(Request $request, Requisition $requisition)
    {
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

        if (! $user->isAdmin() && ! $user->isFinance()) {
            return response()->json(['message' => 'Only finance and admins can export financial data.'], 403);
        }

        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="boxq_financial_export.csv"',
        ];

        return response()->stream(function () {
            $file = fopen('php://output', 'w');

            fputcsv($file, [
                'ID', 'Requester', 'Department', 'Status', 'Currency', 'Total Price',
                'Exchange Rate', 'USD Equivalent', 'Amount Paid (IDR)', 'Created At', 'Paid At',
            ]);

            Requisition::query()->orderBy('created_at', 'desc')->chunk(500, function ($requisitions) use ($file) {
                foreach ($requisitions as $requisition) {
                    fputcsv($file, [
                        (string) $requisition->getKey(),
                        $requisition->requester,
                        $requisition->department,
                        $requisition->status,
                        $requisition->currency,
                        $requisition->total_price,
                        $requisition->exchange_rate,
                        $requisition->baseAmountUsd(),
                        $requisition->amount_paid ?? 0,
                        $requisition->created_at,
                        $requisition->paid_at,
                    ]);
                }
            });

            fclose($file);
        }, 200, $headers);
    }
}
