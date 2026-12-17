<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;
use MongoDB\Laravel\Eloquent\SoftDeletes;

class Requisition extends Model
{
    use SoftDeletes;

    public const STATUS_DRAFT = 'Draft';

    public const STATUS_PENDING = 'Pending';

    public const STATUS_APPROVED = 'Approved';

    public const STATUS_REJECTED = 'Rejected';

    public const STATUS_CANCELLED = 'Cancelled';

    public const STATUS_PO_CREATED = 'PO Created';

    public const STATUS_RECEIVED = 'Received';

    public const STATUS_PROCESSING_PAYMENT = 'Processing Payment';

    public const STATUS_PARTIALLY_PAID = 'Partially Paid';

    public const STATUS_PAID = 'Paid';

    public const STATUS_PAYMENT_FAILED = 'Payment Failed';

    public const STATUS_RECONCILED = 'Reconciled';

    public const FULFILLMENT_PENDING = 'Pending';

    public const FULFILLMENT_ACKNOWLEDGED = 'Acknowledged';

    public const FULFILLMENT_PREPARING = 'Preparing';

    public const FULFILLMENT_SHIPPED = 'Shipped';

    public const FULFILLMENT_PARTIALLY_DELIVERED = 'Partially Delivered';

    public const FULFILLMENT_DELIVERED = 'Delivered';

    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_PENDING,
        self::STATUS_APPROVED,
        self::STATUS_REJECTED,
        self::STATUS_CANCELLED,
        self::STATUS_PO_CREATED,
        self::STATUS_RECEIVED,
        self::STATUS_PROCESSING_PAYMENT,
        self::STATUS_PARTIALLY_PAID,
        self::STATUS_PAID,
        self::STATUS_PAYMENT_FAILED,
        self::STATUS_RECONCILED,
    ];

    public const COMMITTED_STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_APPROVED,
        self::STATUS_PO_CREATED,
        self::STATUS_RECEIVED,
        self::STATUS_PROCESSING_PAYMENT,
        self::STATUS_PARTIALLY_PAID,
    ];

    public const ACTUAL_SPENT_STATUSES = [
        self::STATUS_PAID,
        self::STATUS_RECONCILED,
    ];

    public const SPEND_STATUSES = [
        self::STATUS_APPROVED,
        self::STATUS_PO_CREATED,
        self::STATUS_RECEIVED,
        self::STATUS_PROCESSING_PAYMENT,
        self::STATUS_PARTIALLY_PAID,
        self::STATUS_PAID,
        self::STATUS_RECONCILED,
    ];

    protected $connection = 'mongodb';

    protected $collection = 'requisitions';

    protected $hidden = [
        'approval_token',
    ];

    protected $fillable = [
        'user_id', 'requester', 'department', 'category', 'justification', 'items',
        'subtotal', 'has_tax', 'tax_amount', 'total_price', 'total_price_usd',
        'currency', 'exchange_rate', 'cost_centers', 'status', 'approval_stage',
        'approval_workflow', 'stage_history',
        'approval_token', 'approval_token_expires_at', 'attachment', 'is_over_budget',
        'budget_status', 'amount_paid', 'reason', 'invoice_attachment', 'invoice_amount',
        'vendor_bank_code', 'vendor_account_number', 'vendor_account_name',
        'vendor_email', 'vendor_address', 'vendor_tax_id', 'vendor_payment_terms',
        'po_number', 'fulfillment_status', 'shipping_carrier', 'tracking_number',
        'expected_delivery_date', 'shipped_at', 'delivered_at', 'fulfillment_notes', 'fulfillment_history',
        'submitted_at', 'approved_at', 'po_issued_at', 'received_at',
        'paid_by', 'paid_at', 'reconciled_by', 'reconciled_at',
        'xendit_disbursement_id', 'payment_failure_reason',
        'cancelled_by', 'cancelled_at',
    ];

    protected $casts = [
        'has_tax' => 'boolean',
        'is_over_budget' => 'boolean',
        'items' => 'array',
        'cost_centers' => 'array',
        'subtotal' => 'float',
        'tax_amount' => 'float',
        'total_price' => 'float',
        'total_price_usd' => 'float',
        'exchange_rate' => 'float',
        'invoice_amount' => 'float',
        'amount_paid' => 'float',
        'approval_token_expires_at' => 'datetime',
        'submitted_at' => 'datetime',
        'approved_at' => 'datetime',
        'po_issued_at' => 'datetime',
        'shipped_at' => 'datetime',
        'delivered_at' => 'datetime',
        'received_at' => 'datetime',
        'paid_at' => 'datetime',
        'reconciled_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    public function isDraft(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isEditable(): bool
    {
        return $this->isDraft();
    }

    public function canBeCancelled(): bool
    {
        return in_array($this->status, [
            self::STATUS_DRAFT,
            self::STATUS_PENDING,
            self::STATUS_APPROVED,
        ], true);
    }

    public function baseAmountUsd(): float
    {
        if ($this->total_price_usd !== null) {
            return round((float) $this->total_price_usd, 2);
        }

        $total = (float) $this->total_price;
        $rate = (float) $this->exchange_rate;

        if ($this->currency === 'IDR' && $rate > 0) {
            return round($total / $rate, 2);
        }

        return round($total, 2);
    }

    public function totalIdr(): float
    {
        $total = (float) $this->total_price;

        if ($this->currency === 'IDR') {
            return round($total, 2);
        }

        return round($total * max((float) $this->exchange_rate, 1), 2);
    }

    public function expectedInvoiceIdr(): float
    {
        $amount = $this->invoice_amount !== null
            ? (float) $this->invoice_amount
            : (float) $this->total_price;

        if ($this->currency === 'IDR') {
            return round($amount, 2);
        }

        return round($amount * max((float) $this->exchange_rate, 1), 2);
    }

    public function remainingIdr(): float
    {
        return max(0, round($this->expectedInvoiceIdr() - (float) $this->amount_paid, 2));
    }
}
