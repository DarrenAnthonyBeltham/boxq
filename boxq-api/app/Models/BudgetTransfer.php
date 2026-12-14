<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class BudgetTransfer extends Model
{
    public const TYPE_REALLOCATION = 'reallocation';

    public const TYPE_ROLLOVER = 'rollover';

    public const TYPE_ADJUSTMENT = 'adjustment';

    protected $connection = 'mongodb';

    protected $collection = 'budget_transfers';

    protected $fillable = [
        'from_budget_id',
        'to_budget_id',
        'from_department',
        'to_department',
        'from_period_key',
        'to_period_key',
        'amount_usd',
        'type',
        'reason',
        'approved_by',
        'approved_by_name',
    ];

    protected $casts = [
        'amount_usd' => 'float',
    ];
}
