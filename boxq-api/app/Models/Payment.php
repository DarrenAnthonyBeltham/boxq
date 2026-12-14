<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class Payment extends Model
{
    public const STATUS_SCHEDULED = 'scheduled';

    public const STATUS_PENDING = 'pending';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    public const STATUS_RECONCILED = 'reconciled';

    protected $connection = 'mongodb';

    protected $collection = 'payments';

    protected $fillable = [
        'requisition_id',
        'invoice_id',
        'purchase_order_id',
        'batch_id',
        'external_id',
        'provider',
        'provider_id',
        'provider_status',
        'payment_method',
        'reference_number',
        'amount',
        'currency',
        'bank_code',
        'account_number',
        'account_name',
        'status',
        'due_date',
        'scheduled_for',
        'created_by',
        'failure_reason',
        'raw_response',
        'remittance_pdf_path',
        'reconciled_at',
        'reconciled_by',
        'bank_statement_ref',
        'retry_count',
        'parent_payment_id',
        'notes',
        'paid_at',
    ];

    protected $casts = [
        'amount' => 'float',
        'retry_count' => 'integer',
        'due_date' => 'date',
        'scheduled_for' => 'date',
        'reconciled_at' => 'datetime',
        'paid_at' => 'datetime',
    ];
}
