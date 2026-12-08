<?php

namespace App\Http\Controllers;

use App\Http\Resources\NotificationResource;
use App\Models\Notification;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    public function index(Request $request)
    {
        $notifications = Notification::query()
            ->where('user_id', (string) $request->user()->getKey())
            ->orderBy('created_at', 'desc')
            ->take((int) config('boxq.notifications.max_per_user'))
            ->get();

        return NotificationResource::collection($notifications)->resolve();
    }

    public function markAsRead(Request $request)
    {
        $validated = $request->validate([
            'id' => ['nullable', 'string'],
        ]);

        $query = Notification::query()
            ->where('user_id', (string) $request->user()->getKey())
            ->where('is_read', false);

        if (! empty($validated['id'])) {
            $query->where('_id', $validated['id']);
        }

        $updated = $query->update(['is_read' => true]);

        return response()->json([
            'message' => 'Notifications marked as read.',
            'updated' => $updated,
        ]);
    }
}
