<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use MongoDB\Laravel\Eloquent\Model;

class GoodsReceipt extends Model
{
    use HasFactory;

    public const STATUS_PARTIAL = 'Partial';

    public const STATUS_COMPLETE = 'Received';

    public const STATUS_DISCREPANCY = 'Discrepancy';

    protected $connection = 'mongodb';

    protected $collection = 'goods_receipts';

    protected $fillable = [
        'grn_number',
        'purchase_order_id',
        'requisition_id',
        'vendor_id',
        'received_by_id',
        'received_by',
        'received_at',
        'warehouse_location',
        'delivery_note_number',
        'notes',
        'status',
        'items',
    ];

    protected $casts = [
        'received_at' => 'datetime',
    ];

    public function totalAcceptedQty(): float
    {
        return (float) collect($this->items ?? [])->sum(fn ($i) => (float) ($i['accepted_qty'] ?? $i['received_qty'] ?? 0));
    }

    public function totalRejectedQty(): float
    {
        return (float) collect($this->items ?? [])->sum(fn ($i) => (float) ($i['rejected_qty'] ?? 0));
    }

    public function totalDamagedQty(): float
    {
        return (float) collect($this->items ?? [])->sum(fn ($i) => (float) ($i['damaged_qty'] ?? 0));
    }
}
