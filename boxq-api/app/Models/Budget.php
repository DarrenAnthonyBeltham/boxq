<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use MongoDB\Laravel\Eloquent\Model;

class Budget extends Model
{
    use HasFactory;

    public const PERIOD_MONTHLY = 'monthly';

    public const PERIOD_QUARTERLY = 'quarterly';

    public const PERIOD_ANNUAL = 'annual';

    public const PERIOD_TYPES = [
        self::PERIOD_MONTHLY,
        self::PERIOD_QUARTERLY,
        self::PERIOD_ANNUAL,
    ];

    public const ENFORCEMENT_HARD_BLOCK = 'hard_block';

    public const ENFORCEMENT_WARN_ONLY = 'warn_only';

    protected $connection = 'mongodb';

    protected $collection = 'budgets';

    protected $fillable = [
        'department',
        'category',
        'period_type',
        'period_key',
        'currency',
        'monthly_limit',
        'allocated_amount',
        'rollover_amount',
        'reallocated_in',
        'reallocated_out',
        'soft_threshold_pct',
        'hard_threshold_pct',
        'enforcement_mode',
        'soft_alert_sent_at',
        'hard_alert_sent_at',
    ];

    protected $casts = [
        'monthly_limit' => 'float',
        'allocated_amount' => 'float',
        'rollover_amount' => 'float',
        'reallocated_in' => 'float',
        'reallocated_out' => 'float',
        'soft_threshold_pct' => 'float',
        'hard_threshold_pct' => 'float',
        'soft_alert_sent_at' => 'datetime',
        'hard_alert_sent_at' => 'datetime',
    ];

    public function baseAllocatedAmount(): float
    {
        if ($this->allocated_amount !== null) {
            return round((float) $this->allocated_amount, 2);
        }

        return round((float) ($this->monthly_limit ?? 0.0), 2);
    }

    public function effectiveLimit(): float
    {
        $total = $this->baseAllocatedAmount()
            + (float) ($this->rollover_amount ?? 0.0)
            + (float) ($this->reallocated_in ?? 0.0)
            - (float) ($this->reallocated_out ?? 0.0);

        return max(0.0, round($total, 2));
    }

    public function softThresholdPct(): float
    {
        return $this->soft_threshold_pct !== null ? (float) $this->soft_threshold_pct : 80.0;
    }

    public function hardThresholdPct(): float
    {
        return $this->hard_threshold_pct !== null ? (float) $this->hard_threshold_pct : 100.0;
    }

    public function enforcementMode(): string
    {
        return $this->enforcement_mode ?: self::ENFORCEMENT_HARD_BLOCK;
    }
}
