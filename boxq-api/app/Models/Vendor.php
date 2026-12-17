<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use MongoDB\Laravel\Eloquent\Model;

class Vendor extends Model
{
    use HasFactory;

    public const STATUS_ONBOARDING = 'onboarding';

    public const STATUS_PENDING_REVIEW = 'pending_review';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_PREFERRED = 'preferred';

    public const STATUS_SUSPENDED = 'suspended';

    public const STATUS_BLOCKED = 'blocked';

    public const STATUSES = [
        self::STATUS_ONBOARDING,
        self::STATUS_PENDING_REVIEW,
        self::STATUS_APPROVED,
        self::STATUS_PREFERRED,
        self::STATUS_SUSPENDED,
        self::STATUS_BLOCKED,
    ];

    public const COMPLIANCE_INCOMPLETE = 'incomplete';

    public const COMPLIANCE_COMPLIANT = 'compliant';

    public const COMPLIANCE_EXPIRING_SOON = 'expiring_soon';

    public const COMPLIANCE_NON_COMPLIANT = 'non_compliant';

    protected $connection = 'mongodb';

    protected $collection = 'vendors';

    protected $fillable = [
        'name',
        'tax_id',
        'tax_id_normalized',
        'payment_terms',
        'email',
        'address',
        'is_active',
        'status',
        'compliance_status',
        'categories',
        'bank_accounts',
        'kyc_documents',
        'scorecard_summary',
        'block_reason',
        'blocked_by',
        'blocked_at',
        'preferred_since',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'blocked_at' => 'datetime',
        'preferred_since' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::saving(function (Vendor $vendor): void {
            $vendor->tax_id_normalized = self::normalizeTaxId($vendor->tax_id);
            if (! $vendor->status) {
                $vendor->status = $vendor->is_active === false ? self::STATUS_SUSPENDED : self::STATUS_APPROVED;
            }
            if (! $vendor->compliance_status) {
                $vendor->compliance_status = self::COMPLIANCE_INCOMPLETE;
            }
        });
    }

    public static function normalizeTaxId(?string $taxId): ?string
    {
        if ($taxId === null) {
            return null;
        }

        $normalized = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', trim($taxId)));

        if ($normalized === '' || $normalized === 'NA') {
            return null;
        }

        return $normalized;
    }

    public function isBlocked(): bool
    {
        return $this->status === self::STATUS_BLOCKED;
    }

    public function isPreferred(): bool
    {
        return $this->status === self::STATUS_PREFERRED;
    }

    public function canReceivePurchaseOrder(): bool
    {
        $status = $this->status ?: self::STATUS_APPROVED;

        return $this->is_active !== false
            && in_array($status, [self::STATUS_APPROVED, self::STATUS_PREFERRED], true)
            && $this->compliance_status !== self::COMPLIANCE_NON_COMPLIANT;
    }
}
