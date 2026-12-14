<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class RfqQuote extends Model
{
    public const STATUS_INVITED = 'invited';

    public const STATUS_SUBMITTED = 'submitted';

    public const STATUS_SHORTLISTED = 'shortlisted';

    public const STATUS_AWARDED = 'awarded';

    public const STATUS_REJECTED = 'rejected';

    protected $connection = 'mongodb';

    protected $collection = 'rfq_quotes';

    protected $fillable = [
        'rfq_id',
        'vendor_id',
        'vendor_name',
        'vendor_email',
        'status',
        'submitted_at',
        'valid_until',
        'lead_time_days',
        'payment_terms',
        'notes',
        'items',
        'total_amount',
        'price_score',
        'delivery_score',
        'quality_score',
        'weighted_score',
    ];

    protected $casts = [
        'lead_time_days' => 'integer',
        'total_amount' => 'float',
        'price_score' => 'float',
        'delivery_score' => 'float',
        'quality_score' => 'float',
        'weighted_score' => 'float',
        'submitted_at' => 'datetime',
        'valid_until' => 'date',
    ];
}
