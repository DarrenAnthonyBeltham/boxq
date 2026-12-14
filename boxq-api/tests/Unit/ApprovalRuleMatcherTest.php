<?php

namespace Tests\Unit;

use App\Models\User;
use App\Services\ApprovalRuleMatcher;
use PHPUnit\Framework\TestCase;

class ApprovalRuleMatcherTest extends TestCase
{
    public function test_selects_highest_priority_matching_rule_by_department_category_currency_and_amount(): void
    {
        $matcher = new ApprovalRuleMatcher;

        $rules = [
            [
                'id' => 'fallback',
                'name' => 'General Rule',
                'priority' => 50,
                'is_active' => true,
                'conditions' => [
                    'departments' => ['*'],
                    'categories' => ['*'],
                    'currencies' => ['*'],
                    'min_amount_usd' => 0,
                    'max_amount_usd' => null,
                    'over_budget_only' => false,
                ],
                'stages' => [],
            ],
            [
                'id' => 'it_hw_idr',
                'name' => 'IT Hardware IDR High',
                'priority' => 10,
                'is_active' => true,
                'conditions' => [
                    'departments' => ['IT', 'Engineering'],
                    'categories' => ['Hardware'],
                    'currencies' => ['IDR'],
                    'min_amount_usd' => 1000,
                    'max_amount_usd' => 10000,
                    'over_budget_only' => false,
                ],
                'stages' => [],
            ],
            [
                'id' => 'inactive_top',
                'name' => 'Inactive Rule',
                'priority' => 1,
                'is_active' => false,
                'conditions' => ['departments' => ['*']],
                'stages' => [],
            ],
        ];

        $matched = $matcher->selectRule($rules, [
            'department' => 'IT',
            'category' => 'Hardware',
            'currency' => 'IDR',
            'amount_usd' => 2500,
            'is_over_budget' => false,
        ]);

        $this->assertNotNull($matched);
        $this->assertSame('it_hw_idr', $matched['id']);

        $other = $matcher->selectRule($rules, [
            'department' => 'Marketing',
            'category' => 'Hardware',
            'currency' => 'IDR',
            'amount_usd' => 2500,
            'is_over_budget' => false,
        ]);

        $this->assertSame('fallback', $other['id']);
    }

    public function test_over_budget_only_condition_only_matches_when_flagged(): void
    {
        $matcher = new ApprovalRuleMatcher;

        $conditions = [
            'departments' => ['*'],
            'categories' => ['*'],
            'currencies' => ['*'],
            'min_amount_usd' => 0,
            'max_amount_usd' => null,
            'over_budget_only' => true,
        ];

        $this->assertFalse($matcher->matches($conditions, ['department' => 'Engineering', 'amount_usd' => 100, 'is_over_budget' => false]));
        $this->assertTrue($matcher->matches($conditions, ['department' => 'Engineering', 'amount_usd' => 100, 'is_over_budget' => true]));
    }

    public function test_parallel_quorum_evaluation_for_all_count_and_any(): void
    {
        $matcher = new ApprovalRuleMatcher;

        // Parallel ALL requires all 2 eligible approvers
        $stepAll = [
            'mode' => 'parallel',
            'quorum' => 'all',
            'eligible_approver_ids' => ['u1', 'u2'],
            'decisions' => [
                ['user_id' => 'u1', 'decision' => 'approved'],
            ],
        ];
        $this->assertSame('pending', $matcher->evaluateStepStatus($stepAll));

        $stepAll['decisions'][] = ['user_id' => 'u2', 'decision' => 'approved'];
        $this->assertSame('approved', $matcher->evaluateStepStatus($stepAll));

        // Parallel COUNT=2 out of 3
        $stepCount = [
            'mode' => 'parallel',
            'quorum' => 'count',
            'quorum_count' => 2,
            'eligible_approver_ids' => ['u1', 'u2', 'u3'],
            'decisions' => [
                ['user_id' => 'u1', 'decision' => 'approved'],
                ['user_id' => 'u2', 'decision' => 'approved'],
            ],
        ];
        $this->assertSame('approved', $matcher->evaluateStepStatus($stepCount));

        // Any rejection immediately rejects the step
        $stepCount['decisions'][] = ['user_id' => 'u3', 'decision' => 'rejected'];
        $this->assertSame('rejected', $matcher->evaluateStepStatus($stepCount));
    }

    public function test_user_can_approve_vp_stage_via_role_or_permission(): void
    {
        $vp = new User(['role' => User::ROLE_VP]);
        $managerWithPerm = new User(['role' => User::ROLE_MANAGER, 'permissions' => ['approvals.vp']]);
        $regularManager = new User(['role' => User::ROLE_MANAGER]);

        $this->assertTrue($vp->canApproveStage('VP'));
        $this->assertTrue($managerWithPerm->canApproveStage('VP'));
        $this->assertFalse($regularManager->canApproveStage('VP'));
    }
}
