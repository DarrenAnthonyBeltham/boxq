<?php

namespace App\Policies;

use App\Models\PurchaseOrder;
use App\Models\User;

class PurchaseOrderPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isAdmin() || $user->isFinance() || $user->isManager() || $user->isVp();
    }

    public function view(User $user, PurchaseOrder $purchaseOrder): bool
    {
        if ($user->isAdmin() || $user->isFinance() || $user->isVp()) {
            return true;
        }

        return $user->isManager()
            && ($purchaseOrder->department === $user->department
                || in_array($purchaseOrder->department, $user->delegatedDepartments(), true));
    }

    public function create(User $user): bool
    {
        return $user->isAdmin() || $user->isFinance() || $user->hasPermission('po.manage');
    }

    public function delete(User $user, PurchaseOrder $purchaseOrder): bool
    {
        return $user->isAdmin() || $user->hasPermission('po.manage');
    }
}
