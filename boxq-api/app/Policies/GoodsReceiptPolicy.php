<?php

namespace App\Policies;

use App\Models\GoodsReceipt;
use App\Models\User;

class GoodsReceiptPolicy
{
    public function viewAny(User $user): bool
    {
        return ! $user->isVendor();
    }

    public function view(User $user, GoodsReceipt $goodsReceipt): bool
    {
        return $user->isAdmin() || $user->isFinance();
    }

    public function create(User $user): bool
    {
        return ! $user->isVendor();
    }
}
