<?php

namespace App\Http\Controllers;

use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function register(RegisterRequest $request): JsonResponse
    {
        if (! (bool) config('boxq.registration.allow_public')) {
            return response()->json([
                'message' => 'Public registration is disabled. Please contact your administrator.',
            ], 403);
        }

        $validated = $request->validated();

        $user = User::create([
            'name' => $validated['name'],
            'email' => strtolower(trim($validated['email'])),
            'password' => $validated['password'],
            'department' => $validated['department'],
            'role' => (string) config('boxq.registration.default_role'),
            'is_active' => true,
            'preferences' => [
                'email_on_status' => true,
                'email_on_new' => true,
            ],
        ]);

        return response()->json([
            'token' => $this->issueToken($user),
            'user' => new UserResource($user),
        ], 201);
    }

    public function login(LoginRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $email = strtolower(trim($validated['email']));

        $user = User::query()->where('email', $email)->first();

        if (! $user || ! Hash::check($validated['password'], (string) $user->password)) {
            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        if (! $user->isActive()) {
            return response()->json(['message' => 'This account has been deactivated.'], 403);
        }

        $user->forceFill(['last_login_at' => now()])->save();

        return response()->json([
            'token' => $this->issueToken($user),
            'user' => new UserResource($user),
        ]);
    }

    private function issueToken(User $user): string
    {
        $plainTextToken = $user->generateTokenString();

        $token = $user->tokens()->create([
            'name' => 'api',
            'token' => hash('sha256', $plainTextToken),
            'abilities' => ['*'],
            'expires_at' => now()->addMinutes((int) config('sanctum.expiration')),
        ]);

        return $token->getKey().'|'.$plainTextToken;
    }

    public function logout(Request $request): JsonResponse
    {
        $token = $request->user()?->currentAccessToken();

        if ($token && method_exists($token, 'delete')) {
            $token->delete();
        }

        return response()->json(['message' => 'Logged out successfully']);
    }

    public function me(Request $request): UserResource
    {
        return new UserResource($request->user());
    }
}
