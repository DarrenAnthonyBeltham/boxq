<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class WebhookEndpoint extends Model
{
    public const EVENTS = [
        'requisition.submitted',
        'requisition.approved',
        'po.created',
        'grn.recorded',
        'invoice.matched',
        'payment.completed',
    ];

    protected $connection = 'mongodb';

    protected $collection = 'webhook_endpoints';

    protected $hidden = ['secret'];

    protected $fillable = [
        'name',
        'url',
        'channel_type', // 'generic' | 'slack' | 'teams'
        'secret',
        'events',
        'is_active',
        'last_status_code',
        'last_triggered_at',
        'created_by',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'last_status_code' => 'integer',
        'last_triggered_at' => 'datetime',
    ];
}
