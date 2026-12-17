<?php

namespace App\Models;

use App\Support\PermissionRegistry;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use MongoDB\Laravel\Auth\User as Authenticatable;

class User extends Authenticatable
{
    use HasApiTokens, Notifiable;

    public const ROLE_EMPLOYEE = 'employee';

    public const ROLE_MANAGER = 'manager';

    public const ROLE_VP = 'vp';

    public const ROLE_FINANCE = 'finance';

    public const ROLE_ADMIN = 'admin';

    public const ROLE_VENDOR = 'vendor';

    public const ROLES = [
        self::ROLE_EMPLOYEE,
        self::ROLE_MANAGER,
        self::ROLE_VP,
        self::ROLE_FINANCE,
        self::ROLE_ADMIN,
        self::ROLE_VENDOR,
    ];

    protected $connection = 'mongodb';

    protected $collection = 'users';

    protected $fillable = [
        'name',
        'email',
        'password',
        'department',
        'role',
        'permissions',
        'entity_ids',
        'default_entity_id',
        'two_factor_enabled',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'sso_provider',
        'sso_subject_id',
        'is_active',
        'preferences',
        'delegated_to_id',
        'delegation_start',
        'delegation_end',
        'api_token',
        'last_login_at',
        'avatar',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'api_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'preferences' => 'array',
            'delegation_start' => 'date',
            'delegation_end' => 'date',
            'last_login_at' => 'datetime',
        ];
    }

    public function isActive(): bool
    {
        return $this->is_active !== false;
    }

    public function hasRole(string ...$roles): bool
    {
        return in_array($this->role, $roles, true);
    }

    public function isAdmin(): bool
    {
        return $this->hasRole(self::ROLE_ADMIN);
    }

    public function isFinance(): bool
    {
        return $this->hasRole(self::ROLE_FINANCE);
    }

    public function isManager(): bool
    {
        return $this->hasRole(self::ROLE_MANAGER);
    }

    public function isVp(): bool
    {
        return $this->hasRole(self::ROLE_VP);
    }

    public function hasPermission(string $permission): bool
    {
        if ($this->isAdmin()) {
            return true;
        }

        $roleDefaults = PermissionRegistry::defaultsForRole((string) $this->role);
        if (in_array($permission, $roleDefaults, true)) {
            return true;
        }

        $permissions = $this->permissions;

        return is_array($permissions) && in_array($permission, $permissions, true);
    }

    public function isVendor(): bool
    {
        return $this->hasRole(self::ROLE_VENDOR);
    }

    public function notificationPreference(string $key, bool $default = true): bool
    {
        $preferences = $this->preferences;

        if (! is_array($preferences) || ! array_key_exists($key, $preferences)) {
            return $default;
        }

        return (bool) $preferences[$key];
    }

    /**
     * Departments this user may approve for because a manager delegated to them.
     *
     * @return array<int, string>
     */
    public function delegatedDepartments(): array
    {
        $startOfToday = now()->startOfDay();
        $endOfToday = now()->endOfDay();

        return static::query()
            ->where('delegated_to_id', (string) $this->getKey())
            ->whereNotNull('delegation_start')
            ->where('delegation_start', '<=', $endOfToday)
            ->where('delegation_end', '>=', $startOfToday)
            ->pluck('department')
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    public function canApproveStage(string $stage): bool
    {
        if ($this->isAdmin()) {
            return true;
        }

        return match ($stage) {
            'Manager' => $this->isManager() || $this->hasPermission('approvals.manager'),
            'VP' => $this->isVp() || $this->hasPermission('approvals.vp'),
            'Finance Director' => $this->isFinance() || $this->hasPermission('approvals.finance'),
            default => $this->hasPermission('approvals.'.strtolower(str_replace(' ', '_', $stage))),
        };
    }
}
