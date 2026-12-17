<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Comment;
use App\Models\Notification;
use App\Models\Requisition;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CommentController extends Controller
{
    public function index(Request $request, Requisition $requisition): JsonResponse
    {
        if ($request->user()->isVendor()) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $this->authorize('view', $requisition);

        $comments = Comment::query()
            ->where('requisition_id', (string) $requisition->getKey())
            ->orderBy('created_at', 'asc')
            ->get();

        return response()->json($comments);
    }

    public function store(Request $request, Requisition $requisition): JsonResponse
    {
        if ($request->user()->isVendor()) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $this->authorize('view', $requisition);

        $validated = $request->validate([
            'body' => ['required', 'string', 'min:1', 'max:2000'],
            'mention_ids' => ['nullable', 'array'],
            'mention_ids.*' => ['string'],
        ]);

        $actor = $request->user();
        $body = strip_tags((string) $validated['body']);
        $mentionedUsers = $this->resolveMentions($body, (array) ($validated['mention_ids'] ?? []));

        $comment = Comment::create([
            'requisition_id' => (string) $requisition->getKey(),
            'user_id' => (string) $actor->getKey(),
            'user_name' => $actor->name,
            'user_role' => $actor->role,
            'body' => $body,
            'mentions' => $mentionedUsers->map(fn (User $u) => [
                'user_id' => (string) $u->getKey(),
                'name' => $u->name,
                'email' => $u->email,
            ])->values()->all(),
        ]);

        $notifiedIds = [(string) $actor->getKey()];

        foreach ($mentionedUsers as $mentioned) {
            $uid = (string) $mentioned->getKey();
            if (in_array($uid, $notifiedIds, true)) {
                continue;
            }
            $notifiedIds[] = $uid;

            Notification::create([
                'user_id' => $uid,
                'title' => "{$actor->name} mentioned you",
                'message' => mb_strimwidth($body, 0, 120, '...'),
                'type' => 'info',
                'link' => '/requisition/'.$requisition->getKey(),
                'is_read' => false,
            ]);
        }

        if ($requisition->user_id && ! in_array((string) $requisition->user_id, $notifiedIds, true)) {
            Notification::create([
                'user_id' => (string) $requisition->user_id,
                'title' => "New comment from {$actor->name}",
                'message' => mb_strimwidth($body, 0, 120, '...'),
                'type' => 'info',
                'link' => '/requisition/'.$requisition->getKey(),
                'is_read' => false,
            ]);
        }

        AuditLog::create([
            'requisition_id' => (string) $requisition->getKey(),
            'user_id' => (string) $actor->getKey(),
            'user_name' => $actor->name,
            'ip_address' => $request->ip(),
            'action' => 'Commented on Requisition',
        ]);

        return response()->json($comment, 201);
    }

    public function mentionableUsers(Request $request): JsonResponse
    {
        if ($request->user()->isVendor()) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $users = User::query()
            ->where('is_active', '!=', false)
            ->where('role', '!=', User::ROLE_VENDOR)
            ->orderBy('name')
            ->limit(100)
            ->get(['_id', 'name', 'email', 'role', 'department'])
            ->map(fn (User $u) => [
                'id' => (string) $u->getKey(),
                'name' => $u->name,
                'email' => $u->email,
                'role' => $u->role,
                'department' => $u->department,
            ])
            ->values();

        return response()->json($users);
    }

    /**
     * @param  array<int, string>  $explicitIds
     */
    private function resolveMentions(string $body, array $explicitIds)
    {
        $users = collect();

        if ($explicitIds !== []) {
            $users = $users->merge(
                User::query()->whereIn('_id', $explicitIds)->where('is_active', '!=', false)->get()
            );
        }

        if (preg_match_all('/@([A-Za-z0-9._-]+@[A-Za-z0-9.-]+|[A-Za-z0-9._-]+)/', $body, $matches)) {
            foreach ($matches[1] as $token) {
                $matched = User::query()
                    ->where('is_active', '!=', false)
                    ->where(function ($q) use ($token) {
                        $q->where('email', 'regexp', '/^'.preg_quote($token, '/').'/i')
                            ->orWhere('name', 'regexp', '/^'.preg_quote($token, '/').'/i');
                    })
                    ->first();
                if ($matched) {
                    $users->push($matched);
                }
            }
        }

        return $users->unique(fn (User $u) => (string) $u->getKey())->values();
    }
}
