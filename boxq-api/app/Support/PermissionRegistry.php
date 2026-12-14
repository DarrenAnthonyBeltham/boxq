<?php

namespace App\Support;

use App\Models\User;

class PermissionRegistry
{
    public const ALL = [
        'requisitions.view_all',
        'requisitions.view_sensitive',
        'approvals.manager',
        'approvals.vp',
        'approvals.finance',
        'budgets.manage',
        'vendors.manage_kyc',
        'payments.execute_batch',
        'analytics.view',
        'analytics.export',
        'audit.export',
        'integrations.manage',
        'entities.manage',
        'compliance.manage',
    ];

    /**
     * @return array<int, string>
     */
    public static function defaultsForRole(string $role): array
    {
        return match ($role) {
            User::ROLE_ADMIN => self::ALL,
            User::ROLE_FINANCE => [
                'requisitions.view_all',
                'requisitions.view_sensitive',
                'approvals.finance',
                'vendors.manage_kyc',
                'payments.execute_batch',
                'analytics.view',
                'analytics.export',
                'audit.export',
            ],
            User::ROLE_VP => [
                'requisitions.view_all',
                'requisitions.view_sensitive',
                'approvals.vp',
                'analytics.view',
                'analytics.export',
            ],
            User::ROLE_MANAGER => [
                'approvals.manager',
                'analytics.view',
            ],
            default => [],
        };
    }
}
