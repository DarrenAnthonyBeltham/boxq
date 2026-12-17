<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use MongoDB\Laravel\Eloquent\Model;

class PurchaseOrder extends Model
{
    use HasFactory;

    public const STATUS_GENERATED = 'Generated';

    public const STATUS_SENT = 'Sent';

    public const STATUS_ACKNOWLEDGED = 'Acknowledged';

    public const STATUS_PARTIALLY_RECEIVED = 'Partially Received';

    public const STATUS_RECEIVED = 'Received';

    public const STATUS_CLOSED = 'Closed';

    public const STATUS_CANCELLED = 'Cancelled';

    public const FULFILLMENT_PENDING = 'Pending';

    public const FULFILLMENT_ACKNOWLEDGED = 'Acknowledged';

    public const FULFILLMENT_PREPARING = 'Preparing';

    public const FULFILLMENT_SHIPPED = 'Shipped';

    public const FULFILLMENT_PARTIALLY_DELIVERED = 'Partially Delivered';

    public const FULFILLMENT_DELIVERED = 'Delivered';

    public const FULFILLMENT_STATUSES = [
        self::FULFILLMENT_PENDING,
        self::FULFILLMENT_ACKNOWLEDGED,
        self::FULFILLMENT_PREPARING,
        self::FULFILLMENT_SHIPPED,
        self::FULFILLMENT_PARTIALLY_DELIVERED,
        self::FULFILLMENT_DELIVERED,
    ];

    public const STATUSES = [
        self::STATUS_GENERATED,
        self::STATUS_SENT,
        self::STATUS_ACKNOWLEDGED,
        self::STATUS_PARTIALLY_RECEIVED,
        self::STATUS_RECEIVED,
        self::STATUS_CLOSED,
        self::STATUS_CANCELLED,
    ];

    protected $connection = 'mongodb';

    protected $collection = 'purchase_orders';

    protected $fillable = [
        'po_number',
        'version',
        'requisition_id',
        'vendor_id',
        'vendor_name',
        'vendor_email',
        'department',
        'currency',
        'status',
        'fulfillment_status',
        'shipping_carrier',
        'tracking_number',
        'expected_delivery_date',
        'shipped_at',
        'delivered_at',
        'fulfillment_notes',
        'fulfillment_history',
        'subtotal',
        'tax_amount',
        'total_amount',
        'payment_terms',
        'delivery_date',
        'shipping_address',
        'terms_and_conditions',
        'items',
        'pdf_path',
        'pdf_url',
        'document_hash_sha256',
        'sent_at',
        'sent_by',
        'acknowledged_at',
        'acknowledged_by_vendor_id',
        'vendor_signature',
        'amendments',
        'closed_at',
        'closed_by',
        'cancelled_at',
        'cancelled_by',
        'cancel_reason',
    ];

    protected $casts = [
        'version' => 'integer',
        'subtotal' => 'float',
        'tax_amount' => 'float',
        'total_amount' => 'float',
        'delivery_date' => 'date',
        'sent_at' => 'datetime',
        'acknowledged_at' => 'datetime',
        'shipped_at' => 'datetime',
        'delivered_at' => 'datetime',
        'closed_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    public function canTransitionTo(string $target): bool
    {
        $allowed = [
            self::STATUS_GENERATED => [self::STATUS_SENT, self::STATUS_ACKNOWLEDGED, self::STATUS_PARTIALLY_RECEIVED, self::STATUS_RECEIVED, self::STATUS_CANCELLED],
            self::STATUS_SENT => [self::STATUS_ACKNOWLEDGED, self::STATUS_PARTIALLY_RECEIVED, self::STATUS_RECEIVED, self::STATUS_CANCELLED],
            self::STATUS_ACKNOWLEDGED => [self::STATUS_SENT, self::STATUS_PARTIALLY_RECEIVED, self::STATUS_RECEIVED, self::STATUS_CLOSED, self::STATUS_CANCELLED],
            self::STATUS_PARTIALLY_RECEIVED => [self::STATUS_RECEIVED, self::STATUS_CLOSED, self::STATUS_CANCELLED],
            self::STATUS_RECEIVED => [self::STATUS_CLOSED],
            self::STATUS_CLOSED => [],
            self::STATUS_CANCELLED => [],
        ];

        $current = $this->status ?: self::STATUS_GENERATED;

        return in_array($target, $allowed[$current] ?? [], true);
    }
}
