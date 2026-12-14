<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class ScheduledReport extends Model
{
    protected $connection = 'mongodb';

    protected $collection = 'scheduled_reports';

    protected $fillable = [
        'user_id',
        'user_name',
        'name',
        'report_type',
        'format',
        'frequency',
        'recipients',
        'filters',
        'is_active',
        'last_sent_at',
        'next_run_at',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'last_sent_at' => 'datetime',
        'next_run_at' => 'datetime',
    ];
}
