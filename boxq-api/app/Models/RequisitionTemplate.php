<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class RequisitionTemplate extends Model
{
    protected $connection = 'mongodb';

    protected $collection = 'requisition_templates';

    protected $fillable = [
        'name',
        'description',
        'scope',
        'department',
        'category',
        'owner_id',
        'owner_name',
        'currency',
        'has_tax',
        'justification',
        'items',
        'cost_centers',
    ];

    protected $casts = [
        'has_tax' => 'boolean',
    ];
}
