<?php

namespace App\Http\Controllers;

use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Resources\UserResource;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Services\TotpService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function __construct(private readonly TotpService $totp) {}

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

        if ((bool) $user->two_factor_enabled && filled($user->two_factor_secret)) {
            $totpCode = trim((string) ($validated['totp_code'] ?? ''));
            $recoveryCode = trim((string) ($validated['recovery_code'] ?? ''));

            if ($totpCode === '' && $recoveryCode === '') {
                $challengeToken = Str::random(48);
                Cache::put("boxq:2fa:challenge:{$challengeToken}", (string) $user->getKey(), now()->addMinutes(5));

                return response()->json([
                    'requires_two_factor' => true,
                    'challenge_token' => $challengeToken,
                    'message' => 'Two-factor authentication code is required.',
                ], 200);
            }

            $this->assertValidTwoFactor($user, $totpCode, $recoveryCode);
        }

        $user->forceFill(['last_login_at' => now()])->save();

        return response()->json([
            'token' => $this->issueToken($user),
            'user' => new UserResource($user),
        ]);
    }

    public function verifyTwoFactorLogin(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'challenge_token' => ['required', 'string', 'max:128'],
            'totp_code' => ['nullable', 'string', 'max:20'],
            'recovery_code' => ['nullable', 'string', 'max:32'],
        ]);

        $userId = Cache::get('boxq:2fa:challenge:'.$validated['challenge_token']);
        if (! $userId) {
            return response()->json(['message' => 'Two-factor challenge expired. Please sign in again.'], 422);
        }

        $user = User::query()->find($userId);
        if (! $user || ! $user->isActive()) {
            return response()->json(['message' => 'Account is unavailable.'], 403);
        }

        $this->assertValidTwoFactor(
            $user,
            trim((string) ($validated['totp_code'] ?? '')),
            trim((string) ($validated['recovery_code'] ?? ''))
        );

        Cache::forget('boxq:2fa:challenge:'.$validated['challenge_token']);
        $user->forceFill(['last_login_at' => now()])->save();

        return response()->json([
            'token' => $this->issueToken($user),
            'user' => new UserResource($user),
        ]);
    }

    private function assertValidTwoFactor(User $user, string $totpCode, string $recoveryCode): void
    {
        if ($totpCode !== '') {
            $secret = decrypt($user->two_factor_secret);
            if ($this->totp->verifyCode($secret, $totpCode)) {
                return;
            }

            throw ValidationException::withMessages([
                'totp_code' => ['Invalid 6-digit authenticator code.'],
            ]);
        }

        if ($recoveryCode !== '') {
            $hashedCodes = is_array($user->two_factor_recovery_codes) ? $user->two_factor_recovery_codes : [];
            $normalized = strtoupper($recoveryCode);
            foreach ($hashedCodes as $idx => $hashed) {
                if (Hash::check($normalized, (string) $hashed)) {
                    unset($hashedCodes[$idx]);
                    $user->two_factor_recovery_codes = array_values($hashedCodes);
                    $user->save();

                    return;
                }
            }

            throw ValidationException::withMessages([
                'recovery_code' => ['Invalid or already used recovery code.'],
            ]);
        }

        throw ValidationException::withMessages([
            'totp_code' => ['Enter your 6-digit authenticator code or a recovery code.'],
        ]);
    }

    private function issueToken(User $user): string
    {
        $plainTextToken = $user->generateTokenString();

        /** @var PersonalAccessToken $token */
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
