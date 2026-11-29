<?php

namespace App\Policies;

use App\Models\Budget;
use App\Models\User;

class BudgetPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isAdmin() || $user->isFinance();
    }

    public function view(User $user, Budget $budget): bool
    {
        return $user->isAdmin()
            || $user->isFinance()
            || $budget->department === $user->department;
    }

    public function create(User $user): bool
    {
        return $user->isAdmin();
    }

    public function update(User $user, Budget $budget): bool
    {
        return $user->isAdmin();
    }
}
