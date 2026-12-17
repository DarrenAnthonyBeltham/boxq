<?php

namespace App\Policies;

use App\Models\User;

class PaymentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isAdmin() || $user->isFinance() || $user->isVp() || $user->hasPermission('payments.schedule') || $user->hasPermission('payments.execute_batch');
    }

    public function manage(User $user): bool
    {
        return $user->isAdmin() || $user->isFinance() || $user->hasPermission('payments.schedule') || $user->hasPermission('payments.execute_batch');
    }
}
