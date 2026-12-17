<?php

namespace App\Policies;

use App\Models\Requisition;
use App\Models\User;
use App\Services\RequisitionWorkflowService;

class RequisitionPolicy
{
    public function viewAny(User $user): bool
    {
        return ! $user->isVendor();
    }

    public function view(User $user, Requisition $requisition): bool
    {
        if ($requisition->isDraft()) {
            return $user->isAdmin() || $this->owns($user, $requisition);
        }

        if ($user->isAdmin() || $user->isFinance() || $user->isVp()) {
            return true;
        }

        if ($this->owns($user, $requisition)) {
            return true;
        }

        if ($user->isManager() && $this->managesDepartment($user, $requisition->department)) {
            return true;
        }

        if (! $user->isVendor() && $this->isAssignedRuleApprover($user, $requisition)) {
            return true;
        }

        return $user->isVendor()
            && $requisition->vendor_email
            && strcasecmp((string) $requisition->vendor_email, (string) $user->email) === 0
            && in_array($requisition->status, [
                Requisition::STATUS_PO_CREATED,
                Requisition::STATUS_RECEIVED,
                Requisition::STATUS_PROCESSING_PAYMENT,
                Requisition::STATUS_PARTIALLY_PAID,
                Requisition::STATUS_PAID,
                Requisition::STATUS_PAYMENT_FAILED,
                Requisition::STATUS_RECONCILED,
            ], true);
    }

    public function create(User $user): bool
    {
        return ! $user->isVendor();
    }

    public function update(User $user, Requisition $requisition): bool
    {
        return $requisition->isEditable()
            && ($user->isAdmin() || $this->owns($user, $requisition));
    }

    public function delete(User $user, Requisition $requisition): bool
    {
        return $user->isAdmin() || ($requisition->isDraft() && $this->owns($user, $requisition));
    }

    public function approve(User $user, Requisition $requisition): bool
    {
        return $this->canActOnStage($user, $requisition);
    }

    public function reject(User $user, Requisition $requisition): bool
    {
        return $this->canActOnStage($user, $requisition);
    }

    public function cancel(User $user, Requisition $requisition): bool
    {
        return $requisition->canBeCancelled()
            && ($user->isAdmin() || $this->owns($user, $requisition));
    }

    public function recall(User $user, Requisition $requisition): bool
    {
        return $requisition->isPending() && $this->owns($user, $requisition);
    }

    public function uploadInvoice(User $user, Requisition $requisition): bool
    {
        return $user->isAdmin() || $user->isFinance() || $user->hasPermission('invoices.create');
    }

    public function assignVendor(User $user, Requisition $requisition): bool
    {
        return $user->isAdmin() || $user->isFinance() || $user->hasPermission('po.manage');
    }

    public function updateStatus(User $user, Requisition $requisition): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        if ($user->isFinance()) {
            return in_array($requisition->status, [
                Requisition::STATUS_APPROVED,
                Requisition::STATUS_PO_CREATED,
                Requisition::STATUS_RECEIVED,
                Requisition::STATUS_PARTIALLY_PAID,
                Requisition::STATUS_PAID,
                Requisition::STATUS_PAYMENT_FAILED,
            ], true);
        }

        return false;
    }

    public function viewSensitive(User $user, Requisition $requisition): bool
    {
        if ($user->isAdmin() || $user->isFinance() || $user->isVp()) {
            return true;
        }

        if ($this->owns($user, $requisition)) {
            return true;
        }

        return $user->isManager() && $this->managesDepartment($user, $requisition->department);
    }

    public function downloadFile(User $user, Requisition $requisition): bool
    {
        return $this->view($user, $requisition);
    }

    public function sendPurchaseOrder(User $user, Requisition $requisition): bool
    {
        return $user->isAdmin() || $user->isFinance() || $user->hasPermission('po.manage');
    }

    public function pay(User $user, Requisition $requisition): bool
    {
        return $user->isAdmin() || $user->isFinance() || $user->hasPermission('payments.schedule');
    }

    private function isAssignedRuleApprover(User $user, Requisition $requisition): bool
    {
        $workflow = $requisition->approval_workflow;
        if (! is_array($workflow) || empty($workflow['steps'])) {
            return false;
        }

        $uid = (string) $user->getKey();
        foreach ((array) $workflow['steps'] as $step) {
            $eligible = array_map('strval', (array) ($step['eligible_approver_ids'] ?? []));
            if (in_array($uid, $eligible, true)) {
                return true;
            }
            foreach ((array) ($step['approvers'] ?? []) as $target) {
                $type = (string) ($target['type'] ?? '');
                $value = (string) ($target['value'] ?? '');
                if ($type === 'user' && $value === $uid) {
                    return true;
                }
                if ($type === 'permission' && $value !== '' && $user->hasPermission($value)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function canActOnStage(User $user, Requisition $requisition): bool
    {
        return app(RequisitionWorkflowService::class)->canAct($user, $requisition);
    }

    private function owns(User $user, Requisition $requisition): bool
    {
        return (string) $requisition->user_id === (string) $user->getKey();
    }

    private function managesDepartment(User $user, string $department): bool
    {
        return $department === $user->department
            || in_array($department, $user->delegatedDepartments(), true);
    }
}
