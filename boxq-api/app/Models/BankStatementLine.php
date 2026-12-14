<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class BankStatementLine extends Model
{
    public const STATUS_UNMATCHED = 'unmatched';

    public const STATUS_MATCHED = 'matched';

    public const STATUS_IGNORED = 'ignored';

    protected $connection = 'mongodb';

    protected $collection = 'bank_statement_lines';

    protected $fillable = [
        'import_batch_id',
        'transaction_date',
        'reference',
        'description',
        'amount',
        'currency',
        'matched_payment_id',
        'matched_by',
        'matched_at',
        'status',
    ];

    protected $casts = [
        'amount' => 'float',
        'transaction_date' => 'date',
        'matched_at' => 'datetime',
    ];
}
