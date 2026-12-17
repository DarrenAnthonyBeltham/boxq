<?php

namespace App\Services;

use App\Models\Requisition;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class RequisitionWorkflowService
{
    public const STAGE_MANAGER = 'Manager';

    public const STAGE_VP = 'VP';

    public const STAGE_FINANCE_DIRECTOR = 'Finance Director';

    public const STAGE_COMPLETED = 'Completed';

    public const STAGE_REJECTED = 'Rejected';

    public function __construct(
        private readonly RequisitionNotifier $notifier,
        private readonly ApprovalMatrixService $matrix,
        private readonly ApprovalRuleMatcher $matcher,
        private readonly BudgetService $budgets
    ) {}

    public function initialize(Requisition $requisition, User $requester): void
    {
        $workflow = $this->matrix->buildWorkflow($requisition, $requester);
        $requisition->submitted_at = now();
        $requisition->approval_workflow = $workflow;

        if (! empty($workflow['auto_approved']) || $workflow['current_step_index'] === null) {
            $requisition->status = Requisition::STATUS_APPROVED;
            $requisition->approval_stage = self::STAGE_COMPLETED;
            $requisition->approved_at = now();
            $this->appendHistory($requisition, self::STAGE_COMPLETED, 'auto_approved', null, 'Auto-approved by rule: '.($workflow['rule_name'] ?? 'Default'));
            $this->clearToken($requisition);
        } else {
            $activeStep = $workflow['steps'][$workflow['current_step_index']];
            $requisition->status = Requisition::STATUS_PENDING;
            $requisition->approval_stage = (string) ($activeStep['name'] ?? self::STAGE_MANAGER);
            $this->issueToken($requisition);
        }

        $requisition->save();

        $firstStageApprovers = null;
        if ($requisition->status === Requisition::STATUS_PENDING
            && is_array($workflow)
            && isset($workflow['current_step_index'], $workflow['steps'][$workflow['current_step_index']])) {
            $activeStep = $workflow['steps'][$workflow['current_step_index']];
            $firstStageApprovers = $this->matrix->resolveApproversForStage(
                $activeStep,
                (string) $requisition->department,
                (string) $requisition->user_id
            );
        }

        $this->notifier->submitted($requisition, $requester, $firstStageApprovers);
    }

    public function canAct(User $user, Requisition $requisition): bool
    {
        if (! $requisition->isPending()) {
            return false;
        }

        if ((string) $requisition->user_id === (string) $user->getKey()) {
            return false;
        }

        $workflow = $requisition->approval_workflow;

        if (is_array($workflow) && isset($workflow['current_step_index'], $workflow['steps'][$workflow['current_step_index']])) {
            $step = $workflow['steps'][$workflow['current_step_index']];

            // Prevent any user (including admins) from voting twice on a parallel step.
            foreach ((array) ($step['decisions'] ?? []) as $decision) {
                if ((string) ($decision['user_id'] ?? '') === (string) $user->getKey()) {
                    return false;
                }
            }

            if ($user->isAdmin()) {
                return true;
            }

            $eligibleIds = array_map('strval', (array) ($step['eligible_approver_ids'] ?? []));

            if (in_array((string) $user->getKey(), $eligibleIds, true)) {
                return true;
            }

            // Dynamic fallback check in case a user was promoted or delegated after submission.
            foreach ((array) ($step['approvers'] ?? []) as $target) {
                $type = (string) ($target['type'] ?? '');
                $value = (string) ($target['value'] ?? '');

                if ($type === 'department_manager' && $user->isManager()
                    && ($requisition->department === $user->department
                        || in_array($requisition->department, $user->delegatedDepartments(), true))) {
                    return true;
                }

                if ($type === 'role' && $value !== '' && $user->role === $value) {
                    return true;
                }

                if ($type === 'permission' && $value !== '' && $user->hasPermission($value)) {
                    return true;
                }

                if ($type === 'user' && $value !== '' && (string) $user->getKey() === $value) {
                    return true;
                }
            }

            return false;
        }

        if ($user->isAdmin()) {
            return true;
        }

        // Legacy fallback for requisitions created before the approval matrix snapshot existed.
        return match ($requisition->approval_stage) {
            self::STAGE_MANAGER => $user->isManager()
                && ($requisition->department === $user->department
                    || in_array($requisition->department, $user->delegatedDepartments(), true)),
            self::STAGE_VP => $user->isVp() || $user->hasPermission('approvals.vp'),
            self::STAGE_FINANCE_DIRECTOR => $user->isFinance() || $user->hasPermission('approvals.finance'),
            default => $user->canApproveStage((string) $requisition->approval_stage),
        };
    }

    public function approve(Requisition $requisition, ?User $approver = null, ?string $reason = null): Requisition
    {
        return Cache::lock('boxq:workflow:'.$requisition->getKey(), 10)->block(5, function () use ($requisition, $approver, $reason) {
            $requisition->refresh();

            if (! $requisition->isPending()) {
                throw new DomainException('This request is not awaiting approval.');
            }

            $workflow = $requisition->approval_workflow;

            if (is_array($workflow) && isset($workflow['current_step_index'], $workflow['steps'][$workflow['current_step_index']])) {
                return $this->approveWorkflowStep($requisition, $workflow, $approver, $reason);
            }

            return $this->approveLegacy($requisition, $approver, $reason);
        });
    }

    public function reject(Requisition $requisition, ?User $approver = null, ?string $reason = null): Requisition
    {
        return Cache::lock('boxq:workflow:'.$requisition->getKey(), 10)->block(5, function () use ($requisition, $approver, $reason) {
            $requisition->refresh();

            if (! $requisition->isPending()) {
                throw new DomainException('This request is not awaiting approval.');
            }

            $workflow = $requisition->approval_workflow;

            if (is_array($workflow) && isset($workflow['current_step_index'], $workflow['steps'][$workflow['current_step_index']])) {
                $idx = $workflow['current_step_index'];
                $workflow['steps'][$idx]['status'] = 'rejected';
                $workflow['steps'][$idx]['completed_at'] = now()->toISOString();
                $workflow['steps'][$idx]['decisions'][] = [
                    'user_id' => $approver ? (string) $approver->getKey() : 'email',
                    'user_name' => $approver?->name ?: 'Email Approver',
                    'decision' => 'rejected',
                    'reason' => $reason,
                    'decided_at' => now()->toISOString(),
                ];
                $workflow['current_step_index'] = null;
                $requisition->approval_workflow = $workflow;
            }

            $this->appendHistory($requisition, (string) $requisition->approval_stage, 'rejected', $approver, $reason);

            $requisition->status = Requisition::STATUS_REJECTED;
            $requisition->approval_stage = self::STAGE_REJECTED;
            $requisition->reason = $reason ?: 'Rejected by '.($approver?->name ?: 'approver');
            $this->clearToken($requisition);
            $requisition->save();
            $this->budgets->release($requisition);

            $this->notifier->rejected($requisition);
            app(WebhookDispatcher::class)->dispatchEvent('requisition.rejected', [
                'requisition_id' => (string) $requisition->getKey(),
                'department' => $requisition->department,
                'reason' => $requisition->reason,
                'summary' => "Requisition #{$requisition->getKey()} rejected ({$requisition->reason}).",
            ]);

            return $requisition;
        });
    }

    public function issueToken(Requisition $requisition): void
    {
        $requisition->approval_token = Str::random(64);
        $requisition->approval_token_expires_at = now()->addHours(
            max(1, (int) config('boxq.approvals.token_ttl_hours'))
        );
    }

    public function clearToken(Requisition $requisition): void
    {
        $requisition->approval_token = null;
        $requisition->approval_token_expires_at = null;
    }

    /**
     * @param  array<string, mixed>  $workflow
     */
    private function approveWorkflowStep(Requisition $requisition, array $workflow, ?User $approver, ?string $reason): Requisition
    {
        $idx = (int) $workflow['current_step_index'];
        $step = $workflow['steps'][$idx];

        if ($approver === null && ($step['mode'] ?? 'serial') === 'parallel' && ($step['quorum'] ?? 'any') !== 'any') {
            throw new DomainException('Parallel quorum approvals require signing in to BoxQ so each approver identity is verified.');
        }

        if ($approver !== null) {
            foreach ((array) ($step['decisions'] ?? []) as $decision) {
                if ((string) ($decision['user_id'] ?? '') === (string) $approver->getKey()) {
                    throw new DomainException('You have already recorded a decision for this approval stage.');
                }
            }
        }

        $step['decisions'][] = [
            'user_id' => $approver ? (string) $approver->getKey() : 'email',
            'user_name' => $approver?->name ?: 'Email Approver',
            'decision' => 'approved',
            'reason' => $reason,
            'decided_at' => now()->toISOString(),
        ];

        $this->appendHistory($requisition, (string) ($step['name'] ?? 'Approval'), 'approved', $approver, $reason);

        $stepStatus = $this->matcher->evaluateStepStatus($step);

        if ($stepStatus === 'pending') {
            // Parallel quorum not yet complete; record partial vote and invalidate any shared email token.
            $workflow['steps'][$idx] = $step;
            $requisition->approval_workflow = $workflow;
            if ($approver === null) {
                $this->clearToken($requisition);
            }
            if ($reason) {
                $requisition->reason = $reason;
            }
            $requisition->save();

            return $requisition;
        }

        $step['status'] = 'approved';
        $step['completed_at'] = now()->toISOString();
        $workflow['steps'][$idx] = $step;

        $nextIdx = null;
        for ($i = $idx + 1; $i < count($workflow['steps']); $i++) {
            if (($workflow['steps'][$i]['status'] ?? 'pending') === 'pending') {
                $nextIdx = $i;
                break;
            }
        }

        if ($nextIdx === null) {
            $workflow['current_step_index'] = null;
            $requisition->approval_workflow = $workflow;
            $requisition->status = Requisition::STATUS_APPROVED;
            $requisition->approval_stage = self::STAGE_COMPLETED;
            $requisition->approved_at = now();
            $this->clearToken($requisition);
        } else {
            $nextStep = $workflow['steps'][$nextIdx];
            $nextStep['started_at'] = now()->toISOString();
            $nextStep['sla_due_at'] = now()->addHours(max(1, (int) ($nextStep['sla_hours'] ?? 24)))->toISOString();
            $workflow['steps'][$nextIdx] = $nextStep;
            $workflow['current_step_index'] = $nextIdx;

            $requisition->approval_workflow = $workflow;
            $requisition->approval_stage = (string) ($nextStep['name'] ?? 'Approval');
            $this->issueToken($requisition);
        }

        if ($reason) {
            $requisition->reason = $reason;
        }

        $requisition->save();

        if ($requisition->status === Requisition::STATUS_APPROVED) {
            $this->notifier->approved($requisition);
            app(WebhookDispatcher::class)->dispatchEvent('requisition.approved', [
                'requisition_id' => (string) $requisition->getKey(),
                'department' => $requisition->department,
                'total_price' => (float) $requisition->total_price,
                'currency' => (string) $requisition->currency,
                'summary' => "Requisition #{$requisition->getKey()} approved ({$requisition->currency} {$requisition->total_price}).",
            ]);
        } else {
            $nextStep = $workflow['steps'][$workflow['current_step_index']];
            $resolvedUsers = $this->matrix->resolveApproversForStage(
                $nextStep,
                (string) $requisition->department,
                (string) $requisition->user_id
            );

            if ($resolvedUsers->isNotEmpty()) {
                $this->notifier->notifyUsersForStage($requisition, (string) $requisition->approval_stage, $resolvedUsers);
            } else {
                $this->notifier->stageAdvanced($requisition, (string) $requisition->approval_stage);
            }
        }

        return $requisition;
    }

    private function approveLegacy(Requisition $requisition, ?User $approver, ?string $reason): Requisition
    {
        $stage = $requisition->approval_stage;

        if (! in_array($stage, [self::STAGE_MANAGER, self::STAGE_VP, self::STAGE_FINANCE_DIRECTOR], true)) {
            throw new DomainException('This request has no pending approval stage.');
        }

        $this->appendHistory($requisition, (string) $stage, 'approved', $approver, $reason);

        if ($stage === self::STAGE_MANAGER) {
            if ($requisition->baseAmountUsd() > (float) config('boxq.approvals.vp_above_usd')) {
                $requisition->approval_stage = self::STAGE_VP;
                $this->issueToken($requisition);
            } else {
                $requisition->status = Requisition::STATUS_APPROVED;
                $requisition->approval_stage = self::STAGE_COMPLETED;
                $requisition->approved_at = now();
                $this->clearToken($requisition);
            }
        } elseif ($stage === self::STAGE_VP) {
            $requisition->approval_stage = self::STAGE_FINANCE_DIRECTOR;
            $this->issueToken($requisition);
        } else {
            $requisition->status = Requisition::STATUS_APPROVED;
            $requisition->approval_stage = self::STAGE_COMPLETED;
            $requisition->approved_at = now();
            $this->clearToken($requisition);
        }

        if ($reason) {
            $requisition->reason = $reason;
        }

        $requisition->save();

        if ($requisition->status === Requisition::STATUS_APPROVED) {
            $this->notifier->approved($requisition);
            app(WebhookDispatcher::class)->dispatchEvent('requisition.approved', [
                'requisition_id' => (string) $requisition->getKey(),
                'department' => $requisition->department,
                'total_price' => (float) $requisition->total_price,
                'currency' => (string) $requisition->currency,
                'summary' => "Requisition #{$requisition->getKey()} approved ({$requisition->currency} {$requisition->total_price}).",
            ]);
        } else {
            $this->notifier->stageAdvanced($requisition, (string) $requisition->approval_stage);
        }

        return $requisition;
    }

    private function appendHistory(
        Requisition $requisition,
        string $stage,
        string $action,
        ?User $actor,
        ?string $reason
    ): void {
        $history = is_array($requisition->stage_history) ? $requisition->stage_history : [];
        $history[] = [
            'stage' => $stage,
            'action' => $action,
            'actor_id' => $actor ? (string) $actor->getKey() : 'system',
            'actor_name' => $actor?->name ?: 'System',
            'reason' => $reason,
            'at' => now()->toISOString(),
        ];
        $requisition->stage_history = $history;
    }
}
