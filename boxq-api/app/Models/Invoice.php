<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class Invoice extends Model
{
    public const STATUS_SUBMITTED = 'submitted';

    public const STATUS_APPROVED_FOR_PAYMENT = 'approved_for_payment';

    public const STATUS_PARTIALLY_PAID = 'partially_paid';

    public const STATUS_PAID = 'paid';

    public const STATUS_DISPUTED = 'disputed';

    public const MATCH_UNMATCHED = 'unmatched';

    public const MATCH_MATCHED = 'matched';

    public const MATCH_TOLERANCE = 'matched_with_tolerance';

    public const MATCH_EXCEPTION = 'exception';

    public const MATCH_OVERRIDE = 'override_approved';

    protected $connection = 'mongodb';

    protected $collection = 'invoices';

    protected $fillable = [
        'invoice_number',
        'invoice_number_normalized',
        'vendor_id',
        'vendor_name',
        'purchase_order_id',
        'requisition_id',
        'currency',
        'issue_date',
        'due_date',
        'subtotal',
        'tax_amount',
        'total_amount',
        'amount_paid',
        'file_path',
        'file_hash_sha256',
        'vendor_bank_code',
        'vendor_account_number',
        'vendor_account_name',
        'items',
        'match_status',
        'match_report',
        'override_by',
        'override_by_name',
        'override_reason',
        'override_at',
        'status',
        'created_by',
    ];

    protected $casts = [
        'subtotal' => 'float',
        'tax_amount' => 'float',
        'total_amount' => 'float',
        'amount_paid' => 'float',
        'issue_date' => 'date',
        'due_date' => 'date',
        'override_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::saving(function (Invoice $invoice): void {
            $invoice->invoice_number_normalized = self::normalizeNumber($invoice->invoice_number);
        });
    }

    public static function normalizeNumber(?string $number): ?string
    {
        if ($number === null) {
            return null;
        }

        $norm = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', trim($number)));

        return $norm !== '' ? $norm : null;
    }

    public function isPayable(): bool
    {
        return in_array($this->match_status, [
            self::MATCH_MATCHED,
            self::MATCH_TOLERANCE,
            self::MATCH_OVERRIDE,
        ], true);
    }

    public function remainingAmount(): float
    {
        return max(0.0, round((float) $this->total_amount - (float) ($this->amount_paid ?? 0.0), 2));
    }
}
