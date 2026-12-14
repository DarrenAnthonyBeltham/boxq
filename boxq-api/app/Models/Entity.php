<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class Entity extends Model
{
    protected $connection = 'mongodb';

    protected $collection = 'entities';

    protected $fillable = [
        'code',
        'name',
        'legal_name',
        'tax_id',
        'base_currency',
        'default_tax_rate',
        'address',
        'is_active',
    ];

    protected $casts = [
        'default_tax_rate' => 'float',
        'is_active' => 'boolean',
    ];
}
