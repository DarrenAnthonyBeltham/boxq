<?php

namespace App\Http\Controllers;

use App\Http\Requests\User\StoreUserRequest;
use App\Http\Requests\User\UpdateDelegationRequest;
use App\Http\Requests\User\UpdateUserRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class UserController extends Controller
{
    public function index(Request $request)
    {
        $this->authorize('viewAny', User::class);

        $currentUser = $request->user();

        if (! $currentUser->isAdmin()) {
            return UserResource::collection(
                User::query()
                    ->where('is_active', '!=', false)
                    ->where('role', '!=', User::ROLE_VENDOR)
                    ->orderBy('name')
                    ->get()
            )->resolve();
        }

        $query = User::query();

        if ($request->filled('search')) {
            $search = (string) $request->input('search');
            $query->where(function ($builder) use ($search) {
                $builder->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('department', 'like', "%{$search}%");
            });
        }

        return UserResource::collection(
            $query->orderBy('created_at', 'desc')->paginate((int) config('boxq.pagination.per_page'))
        );
    }

    public function store(StoreUserRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $user = User::create([
            'name' => $validated['name'],
            'email' => strtolower(trim($validated['email'])),
            'password' => $validated['password'],
            'role' => $validated['role'],
            'department' => $validated['department'],
            'is_active' => $validated['is_active'] ?? true,
            'preferences' => [
                'email_on_status' => true,
                'email_on_new' => true,
            ],
        ]);

        return response()->json(new UserResource($user), 201);
    }

    public function show(Request $request, User $user): UserResource
    {
        $this->authorize('view', $user);

        return new UserResource($user);
    }

    public function update(UpdateUserRequest $request, User $user): UserResource
    {
        $validated = $request->validated();

        if (array_key_exists('email', $validated)) {
            $validated['email'] = strtolower(trim($validated['email']));
        }

        if (! empty($validated['password'])) {
            $user->password = $validated['password'];
            unset($validated['password']);
        } elseif (array_key_exists('password', $validated)) {
            unset($validated['password']);
        }

        $user->fill($validated);
        $user->save();

        if (array_key_exists('is_active', $validated) && $validated['is_active'] === false) {
            $user->tokens()->delete();
        }

        return new UserResource($user);
    }

    public function setDelegation(UpdateDelegationRequest $request): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validated();

        $user->delegated_to_id = $validated['delegated_to_id'] ?? null;
        $user->delegation_start = ! empty($validated['delegation_start'])
            ? Carbon::parse($validated['delegation_start'])->toDateString()
            : null;
        $user->delegation_end = ! empty($validated['delegation_end'])
            ? Carbon::parse($validated['delegation_end'])->toDateString()
            : null;
        $user->save();

        return response()->json(new UserResource($user));
    }
}
