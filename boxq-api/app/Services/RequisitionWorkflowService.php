<?php

namespace App\Services;

use App\Models\Requisition;
use App\Models\User;
use DomainException;
use Illuminate\Support\Str;

class RequisitionWorkflowService
{
    public const STAGE_MANAGER = 'Manager';
    public const STAGE_VP = 'VP';
    public const STAGE_FINANCE_DIRECTOR = 'Finance Director';
    public const STAGE_COMPLETED = 'Completed';
    public const STAGE_REJECTED = 'Rejected';

    public function __construct(private readonly RequisitionNotifier $notifier)
    {
    }

    public function initialize(Requisition $requisition, User $requester): void
    {
        if ($requisition->baseAmountUsd() < (float) config('boxq.approvals.auto_approve_under_usd')) {
            $requisition->status = Requisition::STATUS_APPROVED;
            $requisition->approval_stage = self::STAGE_COMPLETED;
            $this->clearToken($requisition);
        } else {
            $requisition->status = Requisition::STATUS_PENDING;
            $requisition->approval_stage = self::STAGE_MANAGER;
            $this->issueToken($requisition);
        }

        $requisition->save();

        $this->notifier->submitted($requisition, $requester);
    }

    public function canAct(User $user, Requisition $requisition): bool
    {
        if (! $requisition->isPending()) {
            return false;
        }

        if ($user->isAdmin()) {
            return true;
        }

        if ((string) $requisition->user_id === (string) $user->getKey()) {
            return false;
        }

        return match ($requisition->approval_stage) {
            self::STAGE_MANAGER => $user->isManager()
                && ($requisition->department === $user->department
                    || in_array($requisition->department, $user->delegatedDepartments(), true)),
            self::STAGE_FINANCE_DIRECTOR => $user->isFinance(),
            default => false,
        };
    }

    public function approve(Requisition $requisition, ?User $approver = null, ?string $reason = null): Requisition
    {
        if (! $requisition->isPending()) {
            throw new DomainException('This request is not awaiting approval.');
        }

        $stage = $requisition->approval_stage;

        if (! in_array($stage, [self::STAGE_MANAGER, self::STAGE_VP, self::STAGE_FINANCE_DIRECTOR], true)) {
            throw new DomainException('This request has no pending approval stage.');
        }

        if ($stage === self::STAGE_MANAGER) {
            if ($requisition->baseAmountUsd() > (float) config('boxq.approvals.vp_above_usd')) {
                $requisition->approval_stage = self::STAGE_VP;
                $this->issueToken($requisition);
            } else {
                $requisition->status = Requisition::STATUS_APPROVED;
                $requisition->approval_stage = self::STAGE_COMPLETED;
                $this->clearToken($requisition);
            }
        } elseif ($stage === self::STAGE_VP) {
            $requisition->approval_stage = self::STAGE_FINANCE_DIRECTOR;
            $this->issueToken($requisition);
        } else {
            $requisition->status = Requisition::STATUS_APPROVED;
            $requisition->approval_stage = self::STAGE_COMPLETED;
            $this->clearToken($requisition);
        }

        if ($reason) {
            $requisition->reason = $reason;
        }

        $requisition->save();

        if ($requisition->status === Requisition::STATUS_APPROVED) {
            $this->notifier->approved($requisition);
        } else {
            $this->notifier->stageAdvanced($requisition, (string) $requisition->approval_stage);
        }

        return $requisition;
    }

    public function reject(Requisition $requisition, ?User $approver = null, ?string $reason = null): Requisition
    {
        if (! $requisition->isPending()) {
            throw new DomainException('This request is not awaiting approval.');
        }

        $requisition->status = Requisition::STATUS_REJECTED;
        $requisition->approval_stage = self::STAGE_REJECTED;
        $requisition->reason = $reason ?: 'Rejected by '.($approver?->name ?: 'approver');
        $this->clearToken($requisition);
        $requisition->save();

        $this->notifier->rejected($requisition);

        return $requisition;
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
}
