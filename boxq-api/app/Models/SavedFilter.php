<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class SavedFilter extends Model
{
    protected $connection = 'mongodb';

    protected $collection = 'saved_filters';

    protected $fillable = [
        'user_id',
        'resource',
        'name',
        'filters',
        'is_default',
    ];

    protected $casts = [
        'is_default' => 'boolean',
    ];
}
