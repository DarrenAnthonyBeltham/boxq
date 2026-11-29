<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use MongoDB\Laravel\Eloquent\Model;

class GoodsReceipt extends Model
{
    use HasFactory;

    protected $connection = 'mongodb';
    protected $collection = 'goods_receipts';

    protected $fillable = [
        'grn_number',
        'requisition_id',
        'received_by',
        'notes',
        'status',
    ];
}
