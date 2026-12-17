<?php

namespace App\Services;

use App\Models\ApprovalRule;
use App\Models\Requisition;
use App\Models\User;
use Illuminate\Support\Collection;

class ApprovalMatrixService
{
    public function __construct(private readonly ApprovalRuleMatcher $matcher) {}

    /**
     * @return array<int, array<string, mixed>>
     */
    public function activeRules(): array
    {
        $stored = ApprovalRule::query()
            ->where('is_active', true)
            ->orderBy('priority')
            ->get();

        if ($stored->isEmpty()) {
            return $this->matcher->defaultRules(
                (float) config('boxq.approvals.auto_approve_under_usd', 500),
                (float) config('boxq.approvals.vp_above_usd', 5000)
            );
        }

        return $stored->map(fn (ApprovalRule $rule) => [
            'id' => (string) $rule->getKey(),
            'name' => $rule->name,
            'description' => $rule->description,
            'priority' => (int) $rule->priority,
            'is_active' => (bool) $rule->is_active,
            'version' => (int) ($rule->version ?? 1),
            'auto_approve' => (bool) $rule->auto_approve,
            'conditions' => (array) ($rule->conditions ?? []),
            'stages' => (array) ($rule->stages ?? []),
        ])->all();
    }

    /**
     * Build an immutable approval workflow snapshot for a requisition.
     *
     * @return array<string, mixed>
     */
    public function buildWorkflow(Requisition $requisition, ?User $requester = null): array
    {
        $context = [
            'department' => (string) $requisition->department,
            'category' => (string) ($requisition->category ?? ''),
            'currency' => (string) ($requisition->currency ?? 'USD'),
            'amount_usd' => $requisition->baseAmountUsd(),
            'is_over_budget' => (bool) $requisition->is_over_budget,
        ];

        $rule = $this->matcher->selectRule($this->activeRules(), $context);

        if (! $rule) {
            $fallback = $this->matcher->defaultRules(
                (float) config('boxq.approvals.auto_approve_under_usd', 500),
                (float) config('boxq.approvals.vp_above_usd', 5000)
            );
            $rule = $this->matcher->selectRule($fallback, $context) ?? $fallback[1];
        }

        $requesterId = $requester ? (string) $requester->getKey() : (string) $requisition->user_id;
        $steps = [];

        if (! ($rule['auto_approve'] ?? false)) {
            foreach ((array) ($rule['stages'] ?? []) as $index => $stageDef) {
                $approvers = $this->resolveApproversForStage(
                    (array) $stageDef,
                    (string) $requisition->department,
                    $requesterId
                );

                $eligibleIds = $approvers->map(fn (User $u) => (string) $u->getKey())->values()->all();
                $shouldSkip = ! empty($stageDef['skip_if_requester'])
                    && $requesterId !== ''
                    && $approvers->count() === 0
                    && $this->requesterMatchesStage((array) $stageDef, $requester, (string) $requisition->department);

                // Avoid deadlocking when no eligible approver exists (e.g. sole department manager submits own request)
                if (! $shouldSkip && $eligibleIds === []) {
                    $fallbackApprovers = User::query()
                        ->whereIn('role', [User::ROLE_VP, User::ROLE_FINANCE, User::ROLE_ADMIN])
                        ->where('is_active', '!=', false)
                        ->when($requesterId !== '', fn ($q) => $q->where('_id', '!=', $requesterId))
                        ->get();
                    if ($fallbackApprovers->isNotEmpty()) {
                        $approvers = $fallbackApprovers;
                        $eligibleIds = $approvers->map(fn (User $u) => (string) $u->getKey())->values()->all();
                    }
                }

                $steps[] = [
                    'index' => $index,
                    'stage_key' => (string) ($stageDef['stage_key'] ?? 'stage_'.$index),
                    'name' => (string) ($stageDef['name'] ?? 'Stage '.($index + 1)),
                    'mode' => (string) ($stageDef['mode'] ?? 'serial'),
                    'quorum' => (string) ($stageDef['quorum'] ?? 'any'),
                    'quorum_count' => (int) ($stageDef['quorum_count'] ?? 1),
                    'approvers' => (array) ($stageDef['approvers'] ?? []),
                    'eligible_approver_ids' => $eligibleIds,
                    'eligible_approvers' => $approvers->map(fn (User $u) => [
                        'id' => (string) $u->getKey(),
                        'name' => $u->name,
                        'role' => $u->role,
                    ])->values()->all(),
                    'sla_hours' => (int) ($stageDef['sla_hours'] ?? 24),
                    'status' => $shouldSkip ? 'skipped' : 'pending',
                    'started_at' => null,
                    'completed_at' => $shouldSkip ? now()->toISOString() : null,
                    'sla_due_at' => null,
                    'decisions' => [],
                ];
            }

            // Prevent single-stage skip_if_requester from silently auto-approving a non-auto-approve rule
            $hasPending = collect($steps)->contains(fn ($s) => $s['status'] === 'pending');
            if (! $hasPending && $steps !== []) {
                $escalationUsers = User::query()
                    ->whereIn('role', [User::ROLE_VP, User::ROLE_FINANCE, User::ROLE_ADMIN])
                    ->where('is_active', '!=', false)
                    ->when($requesterId !== '', fn ($q) => $q->where('_id', '!=', $requesterId))
                    ->get();
                $steps[] = [
                    'index' => count($steps),
                    'stage_key' => 'escalation_review',
                    'name' => 'Executive / Finance Review',
                    'mode' => 'serial',
                    'quorum' => 'any',
                    'quorum_count' => 1,
                    'approvers' => [['type' => 'role', 'value' => 'finance']],
                    'eligible_approver_ids' => $escalationUsers->map(fn (User $u) => (string) $u->getKey())->values()->all(),
                    'eligible_approvers' => $escalationUsers->map(fn (User $u) => [
                        'id' => (string) $u->getKey(),
                        'name' => $u->name,
                        'role' => $u->role,
                    ])->values()->all(),
                    'sla_hours' => 24,
                    'status' => 'pending',
                    'started_at' => null,
                    'completed_at' => null,
                    'sla_due_at' => null,
                    'decisions' => [],
                ];
            }
        }

        $firstPendingIndex = null;
        foreach ($steps as $idx => $step) {
            if ($step['status'] === 'pending') {
                $firstPendingIndex = $idx;
                $steps[$idx]['started_at'] = now()->toISOString();
                $steps[$idx]['sla_due_at'] = now()->addHours(max(1, (int) $step['sla_hours']))->toISOString();
                break;
            }
        }

        return [
            'rule_id' => (string) ($rule['id'] ?? 'default'),
            'rule_name' => (string) ($rule['name'] ?? 'Default Policy'),
            'rule_version' => (int) ($rule['version'] ?? 1),
            'auto_approved' => (bool) ($rule['auto_approve'] ?? false) || $firstPendingIndex === null,
            'current_step_index' => $firstPendingIndex,
            'steps' => $steps,
        ];
    }

    /**
     * Simulate which rule and approvers would apply for a hypothetical request.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function simulate(array $context): array
    {
        $requisition = new Requisition([
            'department' => (string) ($context['department'] ?? 'Engineering'),
            'category' => (string) ($context['category'] ?? ''),
            'currency' => (string) ($context['currency'] ?? 'USD'),
            'total_price' => (float) ($context['amount_usd'] ?? 0),
            'total_price_usd' => (float) ($context['amount_usd'] ?? 0),
            'exchange_rate' => 1,
            'is_over_budget' => (bool) ($context['is_over_budget'] ?? false),
        ]);

        return $this->buildWorkflow($requisition, null);
    }

    /**
     * Resolve active User models eligible to act on a stage definition.
     *
     * @param  array<string, mixed>  $stageDef
     * @return Collection<int, User>
     */
    public function resolveApproversForStage(array $stageDef, string $department, ?string $excludeUserId = null): Collection
    {
        $resolved = collect();

        foreach ((array) ($stageDef['approvers'] ?? []) as $target) {
            $type = (string) ($target['type'] ?? '');
            $value = (string) ($target['value'] ?? '');

            if ($type === 'department_manager') {
                $managers = User::query()
                    ->where('role', User::ROLE_MANAGER)
                    ->where('department', $department)
                    ->where('is_active', '!=', false)
                    ->get();

                $delegateIds = User::query()
                    ->where('role', User::ROLE_MANAGER)
                    ->where('department', $department)
                    ->whereNotNull('delegated_to_id')
                    ->whereNotNull('delegation_start')
                    ->where('delegation_start', '<=', now()->endOfDay())
                    ->where('delegation_end', '>=', now()->startOfDay())
                    ->pluck('delegated_to_id')
                    ->filter()
                    ->unique()
                    ->values()
                    ->all();

                if ($delegateIds !== []) {
                    $delegates = User::query()
                        ->whereIn('_id', $delegateIds)
                        ->where('is_active', '!=', false)
                        ->get();
                    $managers = $managers->merge($delegates);
                }

                $resolved = $resolved->merge($managers);
            } elseif ($type === 'role' && $value !== '') {
                $users = User::query()
                    ->where('role', $value)
                    ->where('is_active', '!=', false)
                    ->get();
                $resolved = $resolved->merge($users);
            } elseif ($type === 'permission' && $value !== '') {
                $users = User::query()
                    ->where('permissions', $value)
                    ->where('is_active', '!=', false)
                    ->get();
                $resolved = $resolved->merge($users);
            } elseif ($type === 'user' && $value !== '') {
                $user = User::query()
                    ->where('_id', $value)
                    ->where('is_active', '!=', false)
                    ->first();
                if ($user) {
                    $resolved->push($user);
                }
            }
        }

        return $resolved
            ->unique(fn (User $u) => (string) $u->getKey())
            ->reject(fn (User $u) => $excludeUserId !== null && $excludeUserId !== '' && (string) $u->getKey() === $excludeUserId)
            ->values();
    }

    /**
     * Seed default rules into MongoDB if none exist yet.
     *
     * @return Collection<int, ApprovalRule>
     */
    public function seedDefaults(?User $actor = null): Collection
    {
        $defaults = $this->matcher->defaultRules(
            (float) config('boxq.approvals.auto_approve_under_usd', 500),
            (float) config('boxq.approvals.vp_above_usd', 5000)
        );

        $created = collect();

        foreach ($defaults as $ruleData) {
            $rule = ApprovalRule::updateOrCreate(
                ['name' => $ruleData['name']],
                [
                    'description' => $ruleData['description'],
                    'priority' => $ruleData['priority'],
                    'is_active' => $ruleData['is_active'],
                    'version' => $ruleData['version'],
                    'auto_approve' => $ruleData['auto_approve'],
                    'conditions' => $ruleData['conditions'],
                    'stages' => $ruleData['stages'],
                    'created_by' => $actor ? (string) $actor->getKey() : 'system',
                    'updated_by' => $actor ? (string) $actor->getKey() : 'system',
                ]
            );
            $created->push($rule);
        }

        return $created;
    }

    /**
     * @param  array<string, mixed>  $stageDef
     */
    private function requesterMatchesStage(array $stageDef, ?User $requester, string $department): bool
    {
        if (! $requester) {
            return false;
        }

        foreach ((array) ($stageDef['approvers'] ?? []) as $target) {
            $type = (string) ($target['type'] ?? '');
            $value = (string) ($target['value'] ?? '');

            if ($type === 'department_manager' && $requester->isManager() && $requester->department === $department) {
                return true;
            }
            if ($type === 'role' && $requester->role === $value) {
                return true;
            }
            if ($type === 'permission' && $requester->hasPermission($value)) {
                return true;
            }
            if ($type === 'user' && (string) $requester->getKey() === $value) {
                return true;
            }
        }

        return false;
    }
}
