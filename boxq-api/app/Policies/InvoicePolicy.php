<?php

namespace App\Policies;

use App\Models\Invoice;
use App\Models\User;

class InvoicePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isAdmin() || $user->isFinance() || $user->isVp() || $user->isManager();
    }

    public function view(User $user, Invoice $invoice): bool
    {
        if ($user->isAdmin() || $user->isFinance() || $user->isVp()) {
            return true;
        }

        return $user->isManager();
    }

    public function create(User $user): bool
    {
        return $user->isAdmin() || $user->isFinance() || $user->isVendor();
    }

    public function override(User $user, Invoice $invoice): bool
    {
        return $user->isAdmin() || $user->isFinance();
    }
}
