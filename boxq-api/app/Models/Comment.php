<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class Comment extends Model
{
    protected $connection = 'mongodb';

    protected $collection = 'comments';

    protected $fillable = [
        'requisition_id',
        'user_id',
        'user_name',
        'user_role',
        'body',
        'mentions',
    ];
}
