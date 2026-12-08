<?php

namespace App\Policies;

use App\Models\Product;
use App\Models\User;

class ProductPolicy
{
    public function viewAny(User $user): bool
    {
        return ! $user->isVendor();
    }

    public function view(User $user, Product $product): bool
    {
        return ! $user->isVendor();
    }

    public function create(User $user): bool
    {
        return $user->isAdmin() || $user->isFinance();
    }

    public function update(User $user, Product $product): bool
    {
        return $user->isAdmin() || $user->isFinance();
    }

    public function delete(User $user, Product $product): bool
    {
        return $user->isAdmin();
    }
}
