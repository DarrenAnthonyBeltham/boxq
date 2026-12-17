<?php

namespace App\Policies;

use App\Models\Budget;
use App\Models\User;

class BudgetPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isAdmin() || $user->isFinance() || $user->isVp() || $user->hasPermission('budgets.manage');
    }

    public function view(User $user, Budget $budget): bool
    {
        if ($user->isVendor()) {
            return false;
        }

        return $user->isAdmin()
            || $user->isFinance()
            || $user->isVp()
            || $user->hasPermission('budgets.manage')
            || (! empty($user->department) && $budget->department === $user->department);
    }

    public function create(User $user): bool
    {
        return $user->isAdmin() || $user->hasPermission('budgets.manage');
    }

    public function update(User $user, Budget $budget): bool
    {
        return $user->isAdmin() || $user->hasPermission('budgets.manage');
    }
}
