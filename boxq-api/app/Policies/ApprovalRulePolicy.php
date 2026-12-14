<?php

namespace App\Policies;

use App\Models\ApprovalRule;
use App\Models\User;

class ApprovalRulePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isAdmin() || $user->isFinance() || $user->isVp();
    }

    public function create(User $user): bool
    {
        return $user->isAdmin();
    }

    public function update(User $user, ApprovalRule $approvalRule): bool
    {
        return $user->isAdmin();
    }

    public function delete(User $user, ApprovalRule $approvalRule): bool
    {
        return $user->isAdmin();
    }
}
