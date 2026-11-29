<?php

namespace App\Policies;

use App\Models\User;
use App\Models\Vendor;

class VendorPolicy
{
    public function viewAny(User $user): bool
    {
        return ! $user->isVendor();
    }

    public function view(User $user, Vendor $vendor): bool
    {
        return ! $user->isVendor();
    }

    public function create(User $user): bool
    {
        return $user->isAdmin() || $user->isFinance();
    }

    public function update(User $user, Vendor $vendor): bool
    {
        return $user->isAdmin() || $user->isFinance();
    }

    public function delete(User $user, Vendor $vendor): bool
    {
        return $user->isAdmin();
    }
}
