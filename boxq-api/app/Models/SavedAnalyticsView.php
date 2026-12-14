<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class SavedAnalyticsView extends Model
{
    protected $connection = 'mongodb';

    protected $collection = 'saved_analytics_views';

    protected $fillable = [
        'user_id',
        'user_name',
        'name',
        'report_type',
        'is_shared',
        'filters',
    ];

    protected $casts = [
        'is_shared' => 'boolean',
    ];
}
