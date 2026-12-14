<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class VendorDispute extends Model
{
    public const STATUS_OPEN = 'open';

    public const STATUS_INVESTIGATING = 'investigating';

    public const STATUS_RESOLVED = 'resolved';

    public const TYPES = ['quality', 'delivery', 'pricing', 'billing'];

    protected $connection = 'mongodb';

    protected $collection = 'vendor_disputes';

    protected $fillable = [
        'vendor_id',
        'purchase_order_id',
        'invoice_id',
        'type',
        'status',
        'severity',
        'description',
        'resolution',
        'opened_by',
        'opened_by_name',
        'opened_at',
        'resolved_by',
        'resolved_at',
    ];

    protected $casts = [
        'opened_at' => 'datetime',
        'resolved_at' => 'datetime',
    ];
}
