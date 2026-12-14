<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class PaymentBatch extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_PARTIALLY_FAILED = 'partially_failed';

    protected $connection = 'mongodb';

    protected $collection = 'payment_batches';

    protected $fillable = [
        'batch_number',
        'currency',
        'total_amount',
        'payment_count',
        'status',
        'scheduled_date',
        'notes',
        'payment_ids',
        'created_by',
        'created_by_name',
        'approved_by',
        'approved_by_name',
        'approved_at',
        'executed_at',
    ];

    protected $casts = [
        'total_amount' => 'float',
        'payment_count' => 'integer',
        'scheduled_date' => 'date',
        'approved_at' => 'datetime',
        'executed_at' => 'datetime',
    ];
}
