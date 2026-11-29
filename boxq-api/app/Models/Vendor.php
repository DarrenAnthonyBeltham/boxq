<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use MongoDB\Laravel\Eloquent\Model;

class Vendor extends Model
{
    use HasFactory;

    protected $connection = 'mongodb';
    protected $collection = 'vendors';

    protected $fillable = [
        'name',
        'tax_id',
        'payment_terms',
        'email',
        'address',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];
}
