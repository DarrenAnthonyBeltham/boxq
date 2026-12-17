<?php

namespace App\Http\Controllers;

use App\Http\Requests\Budget\StoreBudgetRequest;
use App\Http\Resources\BudgetResource;
use App\Models\Budget;
use App\Models\BudgetReservation;
use App\Models\BudgetTransfer;
use App\Services\BudgetService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BudgetController extends Controller
{
    public function __construct(private readonly BudgetService $budgets) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Budget::class);

        $query = Budget::query()->orderBy('department')->orderBy('category');

        if ($request->filled('period_type')) {
            $query->where('period_type', (string) $request->input('period_type'));
        }

        if ($request->filled('period_key')) {
            $periodKey = (string) $request->input('period_key');
            $query->where(function ($q) use ($periodKey) {
                $q->where('period_key', $periodKey)->orWhereNull('period_key');
            });
        }

        $items = $query->get()->map(function (Budget $budget) {
            $base = (new BudgetResource($budget))->resolve();
            $snapshot = $this->budgets->snapshotForBudget($budget);

            return [
                ...$base,
                'committed' => $snapshot['committed'],
                'spent' => $snapshot['spent'],
                'used' => $snapshot['used'],
                'remaining' => $snapshot['remaining'],
                'utilization_pct' => $snapshot['utilization_pct'],
                'status' => $snapshot['status'],
            ];
        })->values()->all();

        return response()->json($items);
    }

    public function current(Request $request): JsonResponse
    {
        $user = $request->user();
        $department = (string) $request->input('department', $user->department);
        $category = $request->filled('category') ? (string) $request->input('category') : null;
        $periodType = (string) $request->input('period_type', Budget::PERIOD_MONTHLY);
        $periodKey = $request->filled('period_key') ? (string) $request->input('period_key') : null;

        if ($department !== $user->department && ! $user->isAdmin() && ! $user->isFinance() && ! $user->isVp()) {
            return response()->json(['message' => 'You may only view your own department budget.'], 403);
        }

        return response()->json(
            $this->budgets->snapshot($department, $category, $periodKey, $periodType)
        );
    }

    public function store(StoreBudgetRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $amount = (float) ($validated['allocated_amount'] ?? $validated['monthly_limit'] ?? 0.0);
        $periodType = (string) ($validated['period_type'] ?? Budget::PERIOD_MONTHLY);
        $periodKey = $validated['period_key'] ?? null;
        $category = isset($validated['category']) && $validated['category'] !== '' ? (string) $validated['category'] : null;

        $lookup = [
            'department' => (string) $validated['department'],
            'category' => $category,
            'period_type' => $periodType,
            'period_key' => $periodKey,
        ];

        $budget = Budget::query()
            ->where('department', $lookup['department'])
            ->where('category', $lookup['category'])
            ->where('period_type', $lookup['period_type'])
            ->where('period_key', $lookup['period_key'])
            ->first();

        if (! $budget) {
            $budget = new Budget($lookup);
        }

        $budget->fill([
            'period_type' => $periodType,
            'currency' => (string) ($validated['currency'] ?? 'USD'),
            'monthly_limit' => $amount,
            'allocated_amount' => $amount,
            'rollover_amount' => isset($validated['rollover_amount']) ? (float) $validated['rollover_amount'] : (float) ($budget->rollover_amount ?? 0.0),
            'reallocated_in' => (float) ($budget->reallocated_in ?? 0.0),
            'reallocated_out' => (float) ($budget->reallocated_out ?? 0.0),
            'soft_threshold_pct' => (float) ($validated['soft_threshold_pct'] ?? $budget->soft_threshold_pct ?? 80.0),
            'hard_threshold_pct' => (float) ($validated['hard_threshold_pct'] ?? $budget->hard_threshold_pct ?? 100.0),
            'enforcement_mode' => (string) ($validated['enforcement_mode'] ?? $budget->enforcement_mode ?? Budget::ENFORCEMENT_HARD_BLOCK),
        ]);
        $budget->save();

        $base = (new BudgetResource($budget))->resolve();
        $snapshot = $this->budgets->snapshotForBudget($budget);

        return response()->json([
            ...$base,
            'committed' => $snapshot['committed'],
            'spent' => $snapshot['spent'],
            'used' => $snapshot['used'],
            'remaining' => $snapshot['remaining'],
            'utilization_pct' => $snapshot['utilization_pct'],
            'status' => $snapshot['status'],
        ]);
    }

    public function reallocate(Request $request): JsonResponse
    {
        $this->authorize('create', Budget::class);

        $validated = $request->validate([
            'from_budget_id' => ['required', 'string'],
            'to_budget_id' => ['required', 'string'],
            'amount_usd' => ['required', 'numeric', 'gt:0'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $from = Budget::query()->findOrFail($validated['from_budget_id']);
        $to = Budget::query()->findOrFail($validated['to_budget_id']);

        try {
            $transfer = $this->budgets->reallocate(
                $from,
                $to,
                (float) $validated['amount_usd'],
                $request->user(),
                (string) $validated['reason']
            );
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => 'Budget reallocated successfully.',
            'transfer' => $transfer,
        ], 201);
    }

    public function rollover(Request $request): JsonResponse
    {
        $this->authorize('create', Budget::class);

        $validated = $request->validate([
            'from_period_key' => ['required', 'string', 'max:20'],
            'to_period_key' => ['required', 'string', 'max:20', 'different:from_period_key'],
            'period_type' => ['required', 'string', 'in:'.implode(',', Budget::PERIOD_TYPES)],
            'cap_pct' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ]);

        $rolled = $this->budgets->rolloverPeriod(
            (string) $validated['from_period_key'],
            (string) $validated['to_period_key'],
            (string) $validated['period_type'],
            (float) ($validated['cap_pct'] ?? 100.0),
            $request->user()
        );

        return response()->json([
            'message' => 'Period rollover completed.',
            'rolled_count' => count($rolled),
            'details' => $rolled,
        ]);
    }

    public function ledger(Budget $budget): JsonResponse
    {
        $this->authorize('view', $budget);

        $reservations = BudgetReservation::query()
            ->where('budget_id', (string) $budget->getKey())
            ->orderBy('created_at', 'desc')
            ->limit(100)
            ->get();

        $transfers = BudgetTransfer::query()
            ->where(function ($q) use ($budget) {
                $id = (string) $budget->getKey();
                $q->where('from_budget_id', $id)->orWhere('to_budget_id', $id);
            })
            ->orderBy('created_at', 'desc')
            ->limit(100)
            ->get();

        return response()->json([
            'budget' => (new BudgetResource($budget))->resolve(),
            'snapshot' => $this->budgets->snapshotForBudget($budget),
            'reservations' => $reservations,
            'transfers' => $transfers,
        ]);
    }
}
