<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Models\Requisition;
use App\Services\Ai\AiProcurementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AiController extends Controller
{
    public function __construct(private readonly AiProcurementService $ai) {}

    public function approvalSummary(Request $request, Requisition $requisition): JsonResponse
    {
        if ($request->user()->isVendor()) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $this->authorize('view', $requisition);

        return response()->json($this->ai->approvalSummary($requisition));
    }

    public function explainMatch(Invoice $invoice): JsonResponse
    {
        $this->authorize('view', $invoice);

        return response()->json($this->ai->explainMatch($invoice));
    }

    public function nlSpendQuery(Request $request): JsonResponse
    {
        if ($request->user()->isVendor()) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $validated = $request->validate([
            'query' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        return response()->json($this->ai->runNlSpendQuery((string) $validated['query'], $request->user()));
    }

    public function recommendVendors(Request $request): JsonResponse
    {
        if ($request->user()->isVendor()) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $validated = $request->validate([
            'items' => ['nullable', 'array'],
            'items.*' => ['string', 'max:255'],
            'category' => ['nullable', 'string', 'max:100'],
        ]);

        return response()->json([
            'recommendations' => $this->ai->recommendVendors(
                (array) ($validated['items'] ?? []),
                $validated['category'] ?? null
            ),
        ]);
    }
}
