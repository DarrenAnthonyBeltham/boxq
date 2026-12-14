<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class Rfq extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_OPEN = 'open';

    public const STATUS_EVALUATING = 'evaluating';

    public const STATUS_AWARDED = 'awarded';

    public const STATUS_CANCELLED = 'cancelled';

    protected $connection = 'mongodb';

    protected $collection = 'rfqs';

    protected $fillable = [
        'rfq_number',
        'title',
        'description',
        'department',
        'category',
        'currency',
        'requester_id',
        'requester_name',
        'status',
        'submission_deadline',
        'evaluation_criteria',
        'items',
        'invited_vendor_ids',
        'awarded_quote_id',
        'awarded_vendor_id',
        'converted_requisition_id',
        'converted_po_id',
        'published_at',
        'awarded_at',
    ];

    protected $casts = [
        'submission_deadline' => 'date',
        'published_at' => 'datetime',
        'awarded_at' => 'datetime',
    ];

    public function baselineTotal(): float
    {
        return round((float) collect($this->items ?? [])->sum(
            fn ($i) => (float) ($i['qty'] ?? 0) * (float) ($i['baseline_unit_price'] ?? 0)
        ), 2);
    }
}
