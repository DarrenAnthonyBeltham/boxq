<?php

namespace App\Policies;

use App\Models\User;

class UserPolicy
{
    public function viewAny(User $user): bool
    {
        return ! $user->isVendor();
    }

    public function view(User $user, User $model): bool
    {
        return $user->isAdmin() || (string) $user->getKey() === (string) $model->getKey();
    }

    public function create(User $user): bool
    {
        return $user->isAdmin();
    }

    public function update(User $user, User $model): bool
    {
        return $user->isAdmin();
    }

    public function delete(User $user, User $model): bool
    {
        return $user->isAdmin() && (string) $user->getKey() !== (string) $model->getKey();
    }

    public function delegate(User $user): bool
    {
        return $user->isManager() || $user->isAdmin();
    }
}
