<?php

namespace App\Http\Controllers;

use App\Http\Requests\Budget\StoreBudgetRequest;
use App\Http\Resources\BudgetResource;
use App\Models\Budget;
use App\Services\BudgetService;
use Illuminate\Http\Request;

class BudgetController extends Controller
{
    public function __construct(private readonly BudgetService $budgets)
    {
    }

    public function index(Request $request)
    {
        $this->authorize('viewAny', Budget::class);

        return BudgetResource::collection(
            Budget::query()->orderBy('department')->get()
        )->resolve();
    }

    public function current(Request $request)
    {
        $user = $request->user();
        $department = (string) $request->input('department', $user->department);

        if ($department !== $user->department && ! $user->isAdmin() && ! $user->isFinance()) {
            return response()->json(['message' => 'You may only view your own department budget.'], 403);
        }

        return response()->json($this->budgets->snapshot($department));
    }

    public function store(StoreBudgetRequest $request): BudgetResource
    {
        $budget = Budget::updateOrCreate(
            ['department' => $request->validated('department')],
            ['monthly_limit' => (float) $request->validated('monthly_limit')]
        );

        return new BudgetResource($budget);
    }
}
