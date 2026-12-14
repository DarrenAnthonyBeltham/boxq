<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class RecurringRequisition extends Model
{
    protected $connection = 'mongodb';

    protected $collection = 'recurring_requisitions';

    protected $fillable = [
        'name',
        'user_id',
        'user_name',
        'department',
        'category',
        'frequency',
        'auto_submit',
        'is_active',
        'next_run_at',
        'last_run_at',
        'payload',
    ];

    protected $casts = [
        'auto_submit' => 'boolean',
        'is_active' => 'boolean',
        'next_run_at' => 'datetime',
        'last_run_at' => 'datetime',
    ];
}
