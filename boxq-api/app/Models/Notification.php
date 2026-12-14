<?php

namespace App\Models;

use App\Events\NotificationCreated;
use Illuminate\Support\Facades\Log;
use MongoDB\Laravel\Eloquent\Model;
use Throwable;

class Notification extends Model
{
    protected $connection = 'mongodb';

    protected $collection = 'notifications';

    protected $fillable = [
        'user_id',
        'title',
        'message',
        'type',
        'link',
        'is_read',
    ];

    protected $casts = [
        'is_read' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::created(function (Notification $notification): void {
            if (config('broadcasting.default') === 'null' || config('broadcasting.default') === null) {
                return;
            }

            try {
                event(new NotificationCreated($notification));
            } catch (Throwable $e) {
                Log::debug('Real-time notification broadcast skipped.', ['error' => $e->getMessage()]);
            }
        });
    }
}
