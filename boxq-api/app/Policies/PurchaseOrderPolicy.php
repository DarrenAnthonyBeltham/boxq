<?php

namespace App\Policies;

use App\Models\PurchaseOrder;
use App\Models\User;

class PurchaseOrderPolicy
{
    public function viewAny(User $user): bool
    {
        return ! $user->isVendor();
    }

    public function view(User $user, PurchaseOrder $purchaseOrder): bool
    {
        if ($user->isAdmin() || $user->isFinance()) {
            return true;
        }

        return $user->isManager() && $purchaseOrder->department === $user->department;
    }

    public function create(User $user): bool
    {
        return $user->isAdmin() || $user->isFinance();
    }

    public function delete(User $user, PurchaseOrder $purchaseOrder): bool
    {
        return $user->isAdmin();
    }
}
