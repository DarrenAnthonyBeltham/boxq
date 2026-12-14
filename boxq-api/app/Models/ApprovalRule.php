<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class ApprovalRule extends Model
{
    protected $connection = 'mongodb';

    protected $collection = 'approval_rules';

    protected $fillable = [
        'name',
        'description',
        'priority',
        'is_active',
        'version',
        'auto_approve',
        'conditions',
        'stages',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'priority' => 'integer',
        'is_active' => 'boolean',
        'version' => 'integer',
        'auto_approve' => 'boolean',
    ];
}
