<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class BudgetReservation extends Model
{
    public const STATUS_COMMITTED = 'committed';

    public const STATUS_CONSUMED = 'consumed';

    public const STATUS_RELEASED = 'released';

    protected $connection = 'mongodb';

    protected $collection = 'budget_reservations';

    protected $fillable = [
        'budget_id',
        'requisition_id',
        'department',
        'category',
        'period_key',
        'amount_usd',
        'status',
        'committed_at',
        'consumed_at',
        'released_at',
    ];

    protected $casts = [
        'amount_usd' => 'float',
        'committed_at' => 'datetime',
        'consumed_at' => 'datetime',
        'released_at' => 'datetime',
    ];
}
