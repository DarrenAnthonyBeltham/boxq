<?php

namespace App\Policies;

use App\Models\Invoice;
use App\Models\Requisition;
use App\Models\User;

class InvoicePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isAdmin() || $user->isFinance() || $user->isVp() || $user->isManager()
            || $user->hasPermission('invoices.view');
    }

    public function view(User $user, Invoice $invoice): bool
    {
        if ($user->isAdmin() || $user->isFinance() || $user->isVp() || $user->hasPermission('invoices.view')) {
            return true;
        }

        if ($user->isManager()) {
            $req = Requisition::query()->find($invoice->requisition_id);
            if (! $req) {
                return false;
            }

            return $req->department === $user->department
                || in_array($req->department, $user->delegatedDepartments(), true);
        }

        return false;
    }

    public function create(User $user): bool
    {
        return $user->isAdmin() || $user->isFinance() || $user->isVendor() || $user->hasPermission('invoices.create');
    }

    public function override(User $user, Invoice $invoice): bool
    {
        return $user->isAdmin() || $user->isFinance() || $user->hasPermission('invoices.override');
    }
}
