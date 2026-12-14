<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class SavingsRecord extends Model
{
    protected $connection = 'mongodb';

    protected $collection = 'savings_records';

    protected $fillable = [
        'rfq_id',
        'contract_id',
        'requisition_id',
        'purchase_order_id',
        'vendor_id',
        'vendor_name',
        'department',
        'category',
        'currency',
        'source_type',
        'baseline_amount_usd',
        'negotiated_amount_usd',
        'actual_paid_usd',
        'negotiated_savings_usd',
        'realized_savings_usd',
        'recorded_at',
    ];

    protected $casts = [
        'baseline_amount_usd' => 'float',
        'negotiated_amount_usd' => 'float',
        'actual_paid_usd' => 'float',
        'negotiated_savings_usd' => 'float',
        'realized_savings_usd' => 'float',
        'recorded_at' => 'datetime',
    ];
}
