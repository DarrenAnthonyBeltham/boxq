<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use MongoDB\Laravel\Eloquent\Model;

class PurchaseOrder extends Model
{
    use HasFactory;

    protected $connection = 'mongodb';
    protected $collection = 'purchase_orders';

    protected $fillable = [
        'po_number',
        'requisition_id',
        'vendor_id',
        'vendor_name',
        'department',
        'currency',
        'status',
        'total_amount',
        'pdf_path',
        'pdf_url',
    ];

    protected $casts = [
        'total_amount' => 'float',
    ];
}
