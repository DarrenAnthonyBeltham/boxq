<?php

namespace App\Services;

class ApprovalRuleMatcher
{
    /**
     * Evaluate whether a single rule's conditions match a requisition context.
     *
     * @param  array<string, mixed>  $conditions
     * @param  array{department?: ?string, category?: ?string, currency?: ?string, amount_usd?: float|int, is_over_budget?: bool}  $context
     */
    public function matches(array $conditions, array $context): bool
    {
        $department = (string) ($context['department'] ?? '');
        $category = (string) ($context['category'] ?? '');
        $currency = strtoupper((string) ($context['currency'] ?? 'USD'));
        $amountUsd = (float) ($context['amount_usd'] ?? 0.0);
        $isOverBudget = (bool) ($context['is_over_budget'] ?? false);

        if (! $this->matchesWildcardList($conditions['departments'] ?? ['*'], $department)) {
            return false;
        }

        if (! $this->matchesWildcardList($conditions['categories'] ?? ['*'], $category)) {
            return false;
        }

        if (! $this->matchesWildcardList($conditions['currencies'] ?? ['*'], $currency, true)) {
            return false;
        }

        $min = isset($conditions['min_amount_usd']) && $conditions['min_amount_usd'] !== ''
            ? (float) $conditions['min_amount_usd']
            : null;
        $max = isset($conditions['max_amount_usd']) && $conditions['max_amount_usd'] !== ''
            ? (float) $conditions['max_amount_usd']
            : null;

        if ($min !== null && $amountUsd < $min) {
            return false;
        }

        if ($max !== null && $amountUsd > $max) {
            return false;
        }

        if (! empty($conditions['over_budget_only']) && ! $isOverBudget) {
            return false;
        }

        return true;
    }

    /**
     * Select the highest-priority (lowest priority number) active matching rule.
     *
     * @param  array<int, array<string, mixed>>  $rules
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>|null
     */
    public function selectRule(array $rules, array $context): ?array
    {
        $active = array_values(array_filter(
            $rules,
            fn (array $rule) => ($rule['is_active'] ?? true) === true
        ));

        usort($active, fn (array $a, array $b) => ((int) ($a['priority'] ?? 100)) <=> ((int) ($b['priority'] ?? 100)));

        foreach ($active as $rule) {
            if ($this->matches((array) ($rule['conditions'] ?? []), $context)) {
                return $rule;
            }
        }

        return null;
    }

    /**
     * Evaluate whether a workflow step has satisfied its serial/parallel quorum.
     *
     * @param  array<string, mixed>  $step
     * @return 'approved'|'rejected'|'pending'
     */
    public function evaluateStepStatus(array $step): string
    {
        $decisions = (array) ($step['decisions'] ?? []);

        foreach ($decisions as $decision) {
            if (($decision['decision'] ?? null) === 'rejected') {
                return 'rejected';
            }
        }

        $approvedCount = count(array_filter(
            $decisions,
            fn (array $decision) => ($decision['decision'] ?? null) === 'approved'
        ));

        if ($approvedCount === 0) {
            return 'pending';
        }

        $mode = (string) ($step['mode'] ?? 'serial');
        $quorum = (string) ($step['quorum'] ?? ($mode === 'parallel' ? 'all' : 'any'));

        if ($mode === 'serial' || $quorum === 'any') {
            return 'approved';
        }

        $eligibleCount = max(1, count((array) ($step['eligible_approver_ids'] ?? [])));

        if ($quorum === 'all') {
            return $approvedCount >= $eligibleCount ? 'approved' : 'pending';
        }

        $required = max(1, min($eligibleCount, (int) ($step['quorum_count'] ?? 1)));

        return $approvedCount >= $required ? 'approved' : 'pending';
    }

    /**
     * Default fallback rules mirroring legacy config/boxq.php thresholds.
     *
     * @return array<int, array<string, mixed>>
     */
    public function defaultRules(float $autoApproveUnderUsd = 500.0, float $vpAboveUsd = 5000.0): array
    {
        return [
            [
                'id' => 'default_auto_approve',
                'name' => 'Auto-Approve Small Purchases',
                'description' => 'Automatically approves requests below the configured threshold.',
                'priority' => 10,
                'is_active' => true,
                'version' => 1,
                'auto_approve' => true,
                'conditions' => [
                    'departments' => ['*'],
                    'categories' => ['*'],
                    'currencies' => ['*'],
                    'min_amount_usd' => 0,
                    'max_amount_usd' => max(0, round($autoApproveUnderUsd - 0.01, 2)),
                    'over_budget_only' => false,
                ],
                'stages' => [],
            ],
            [
                'id' => 'default_standard_manager',
                'name' => 'Standard Manager Approval',
                'description' => 'Department manager approval for mid-tier purchases.',
                'priority' => 20,
                'is_active' => true,
                'version' => 1,
                'auto_approve' => false,
                'conditions' => [
                    'departments' => ['*'],
                    'categories' => ['*'],
                    'currencies' => ['*'],
                    'min_amount_usd' => $autoApproveUnderUsd,
                    'max_amount_usd' => $vpAboveUsd,
                    'over_budget_only' => false,
                ],
                'stages' => [
                    [
                        'stage_key' => 'manager',
                        'name' => 'Manager',
                        'mode' => 'serial',
                        'quorum' => 'any',
                        'quorum_count' => 1,
                        'approvers' => [
                            ['type' => 'department_manager', 'value' => 'manager'],
                        ],
                        'sla_hours' => 24,
                        'skip_if_requester' => false,
                    ],
                ],
            ],
            [
                'id' => 'default_executive_tier',
                'name' => 'High-Value Multi-Stage Approval',
                'description' => 'Manager -> VP -> Finance Director approval for high-value purchases.',
                'priority' => 30,
                'is_active' => true,
                'version' => 1,
                'auto_approve' => false,
                'conditions' => [
                    'departments' => ['*'],
                    'categories' => ['*'],
                    'currencies' => ['*'],
                    'min_amount_usd' => round($vpAboveUsd + 0.01, 2),
                    'max_amount_usd' => null,
                    'over_budget_only' => false,
                ],
                'stages' => [
                    [
                        'stage_key' => 'manager',
                        'name' => 'Manager',
                        'mode' => 'serial',
                        'quorum' => 'any',
                        'quorum_count' => 1,
                        'approvers' => [
                            ['type' => 'department_manager', 'value' => 'manager'],
                        ],
                        'sla_hours' => 24,
                        'skip_if_requester' => false,
                    ],
                    [
                        'stage_key' => 'vp',
                        'name' => 'VP',
                        'mode' => 'serial',
                        'quorum' => 'any',
                        'quorum_count' => 1,
                        'approvers' => [
                            ['type' => 'role', 'value' => 'vp'],
                            ['type' => 'permission', 'value' => 'approvals.vp'],
                        ],
                        'sla_hours' => 48,
                        'skip_if_requester' => false,
                    ],
                    [
                        'stage_key' => 'finance_director',
                        'name' => 'Finance Director',
                        'mode' => 'serial',
                        'quorum' => 'any',
                        'quorum_count' => 1,
                        'approvers' => [
                            ['type' => 'role', 'value' => 'finance'],
                        ],
                        'sla_hours' => 24,
                        'skip_if_requester' => false,
                    ],
                ],
            ],
        ];
    }

    private function matchesWildcardList(mixed $allowed, string $value, bool $caseInsensitive = false): bool
    {
        if (! is_array($allowed) || $allowed === [] || in_array('*', $allowed, true)) {
            return true;
        }

        if ($value === '') {
            return false;
        }

        foreach ($allowed as $candidate) {
            $candidateStr = (string) $candidate;
            if ($candidateStr === '*') {
                return true;
            }
            if ($caseInsensitive ? strcasecmp($candidateStr, $value) === 0 : $candidateStr === $value) {
                return true;
            }
        }

        return false;
    }
}
