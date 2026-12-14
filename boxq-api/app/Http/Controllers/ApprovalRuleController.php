<?php

namespace App\Http\Controllers;

use App\Http\Requests\ApprovalRule\StoreApprovalRuleRequest;
use App\Http\Resources\ApprovalRuleResource;
use App\Models\ApprovalRule;
use App\Services\ApprovalMatrixService;
use App\Services\ApprovalSlaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ApprovalRuleController extends Controller
{
    public function __construct(
        private readonly ApprovalMatrixService $matrix,
        private readonly ApprovalSlaService $slas
    ) {}

    public function overdueApprovals(Request $request): JsonResponse
    {
        $items = $this->slas->overdueRequisitions($request->user());

        return response()->json([
            'count' => count($items),
            'overdue' => $items,
        ]);
    }

    public function index(): JsonResponse
    {
        $this->authorize('viewAny', ApprovalRule::class);

        $rules = ApprovalRule::query()->orderBy('priority')->orderBy('created_at')->get();

        return response()->json([
            'rules' => ApprovalRuleResource::collection($rules)->resolve(),
            'using_defaults' => $rules->isEmpty(),
            'effective_rules' => $this->matrix->activeRules(),
        ]);
    }

    public function store(StoreApprovalRuleRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $rule = ApprovalRule::create([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'priority' => (int) $validated['priority'],
            'is_active' => $validated['is_active'] ?? true,
            'version' => 1,
            'auto_approve' => (bool) ($validated['auto_approve'] ?? false),
            'conditions' => $this->normalizeConditions($validated['conditions']),
            'stages' => ($validated['auto_approve'] ?? false) ? [] : $this->normalizeStages($validated['stages'] ?? []),
            'created_by' => (string) $request->user()->getKey(),
            'updated_by' => (string) $request->user()->getKey(),
        ]);

        return response()->json(new ApprovalRuleResource($rule), 201);
    }

    public function update(StoreApprovalRuleRequest $request, ApprovalRule $approvalRule): JsonResponse
    {
        $this->authorize('update', $approvalRule);
        $validated = $request->validated();

        $approvalRule->fill([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'priority' => (int) $validated['priority'],
            'is_active' => $validated['is_active'] ?? true,
            'version' => ((int) ($approvalRule->version ?? 1)) + 1,
            'auto_approve' => (bool) ($validated['auto_approve'] ?? false),
            'conditions' => $this->normalizeConditions($validated['conditions']),
            'stages' => ($validated['auto_approve'] ?? false) ? [] : $this->normalizeStages($validated['stages'] ?? []),
            'updated_by' => (string) $request->user()->getKey(),
        ]);
        $approvalRule->save();

        return response()->json(new ApprovalRuleResource($approvalRule));
    }

    public function destroy(ApprovalRule $approvalRule): JsonResponse
    {
        $this->authorize('delete', $approvalRule);
        $approvalRule->delete();

        return response()->json(null, 204);
    }

    public function reorder(Request $request): JsonResponse
    {
        $this->authorize('create', ApprovalRule::class);

        $validated = $request->validate([
            'order' => ['required', 'array', 'min:1'],
            'order.*.id' => ['required', 'string'],
            'order.*.priority' => ['required', 'integer', 'min:1'],
        ]);

        foreach ($validated['order'] as $entry) {
            ApprovalRule::query()
                ->where('_id', $entry['id'])
                ->update(['priority' => (int) $entry['priority']]);
        }

        $rules = ApprovalRule::query()->orderBy('priority')->get();

        return response()->json(ApprovalRuleResource::collection($rules)->resolve());
    }

    public function simulate(Request $request): JsonResponse
    {
        $this->authorize('viewAny', ApprovalRule::class);

        $validated = $request->validate([
            'department' => ['required', 'string', 'max:100'],
            'category' => ['nullable', 'string', 'max:100'],
            'currency' => ['required', 'string', 'max:10'],
            'amount_usd' => ['required', 'numeric', 'min:0'],
            'is_over_budget' => ['nullable', 'boolean'],
        ]);

        return response()->json($this->matrix->simulate($validated));
    }

    public function seedDefaults(Request $request): JsonResponse
    {
        $this->authorize('create', ApprovalRule::class);

        $rules = $this->matrix->seedDefaults($request->user());

        return response()->json(ApprovalRuleResource::collection($rules)->resolve(), 201);
    }

    /**
     * @param  array<string, mixed>  $conditions
     * @return array<string, mixed>
     */
    private function normalizeConditions(array $conditions): array
    {
        return [
            'departments' => ! empty($conditions['departments']) ? array_values($conditions['departments']) : ['*'],
            'categories' => ! empty($conditions['categories']) ? array_values($conditions['categories']) : ['*'],
            'currencies' => ! empty($conditions['currencies']) ? array_values($conditions['currencies']) : ['*'],
            'min_amount_usd' => isset($conditions['min_amount_usd']) && $conditions['min_amount_usd'] !== ''
                ? (float) $conditions['min_amount_usd']
                : 0.0,
            'max_amount_usd' => isset($conditions['max_amount_usd']) && $conditions['max_amount_usd'] !== ''
                ? (float) $conditions['max_amount_usd']
                : null,
            'over_budget_only' => (bool) ($conditions['over_budget_only'] ?? false),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $stages
     * @return array<int, array<string, mixed>>
     */
    private function normalizeStages(array $stages): array
    {
        return array_values(array_map(function (array $stage, int $index): array {
            return [
                'stage_key' => (string) ($stage['stage_key'] ?? 'stage_'.($index + 1)),
                'name' => (string) $stage['name'],
                'mode' => (string) ($stage['mode'] ?? 'serial'),
                'quorum' => (string) ($stage['quorum'] ?? (($stage['mode'] ?? 'serial') === 'parallel' ? 'all' : 'any')),
                'quorum_count' => max(1, (int) ($stage['quorum_count'] ?? 1)),
                'sla_hours' => max(1, (int) ($stage['sla_hours'] ?? 24)),
                'skip_if_requester' => (bool) ($stage['skip_if_requester'] ?? false),
                'approvers' => array_values((array) ($stage['approvers'] ?? [])),
            ];
        }, $stages, array_keys($stages)));
    }
}
