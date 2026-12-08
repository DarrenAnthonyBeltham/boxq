<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class Payment extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_FAILED = 'failed';

    protected $connection = 'mongodb';
    protected $collection = 'payments';

    protected $fillable = [
        'requisition_id',
        'external_id',
        'provider',
        'provider_id',
        'provider_status',
        'amount',
        'currency',
        'bank_code',
        'account_number',
        'account_name',
        'status',
        'created_by',
        'failure_reason',
        'raw_response',
        'paid_at',
    ];

    protected $casts = [
        'amount' => 'float',
        'raw_response' => 'array',
        'paid_at' => 'datetime',
    ];
}
