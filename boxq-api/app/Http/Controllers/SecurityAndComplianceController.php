<?php

namespace App\Http\Controllers;

use App\Http\Resources\UserResource;
use App\Models\AuditLog;
use App\Models\Entity;
use App\Models\PersonalAccessToken;
use App\Models\Requisition;
use App\Models\User;
use App\Services\SsoService;
use App\Services\TotpService;
use App\Support\PermissionRegistry;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class SecurityAndComplianceController extends Controller
{
    public function __construct(
        private readonly TotpService $totp,
        private readonly SsoService $sso
    ) {}

    // --- 2FA (TOTP) ---
    public function setupTwoFactor(Request $request): JsonResponse
    {
        $user = $request->user();
        $secret = $this->totp->generateSecret();
        $user->two_factor_secret = encrypt($secret);
        $user->two_factor_enabled = false;
        $user->save();

        return response()->json([
            'secret' => $secret,
            'otpauth_uri' => $this->totp->otpAuthUri('BoxQ', (string) $user->email, $secret),
        ]);
    }

    public function enableTwoFactor(Request $request): JsonResponse
    {
        $validated = $request->validate(['code' => ['required', 'string', 'size:6']]);
        $user = $request->user();

        if (! $user->two_factor_secret) {
            return response()->json(['message' => 'Run 2FA setup first.'], 422);
        }

        $secret = decrypt($user->two_factor_secret);
        if (! $this->totp->verifyCode($secret, (string) $validated['code'])) {
            return response()->json(['message' => 'Invalid 6-digit authenticator code.'], 422);
        }

        $codes = $this->totp->generateRecoveryCodes(8);
        $user->two_factor_enabled = true;
        $user->two_factor_recovery_codes = array_map(fn ($c) => Hash::make($c), $codes);
        $user->save();

        return response()->json([
            'two_factor_enabled' => true,
            'recovery_codes' => $codes,
        ]);
    }

    public function disableTwoFactor(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'password' => ['nullable', 'string'],
            'code' => ['nullable', 'string', 'size:6'],
        ]);

        $user = $request->user();
        $verified = false;

        if (! empty($validated['password']) && Hash::check((string) $validated['password'], (string) $user->password)) {
            $verified = true;
        } elseif (! empty($validated['code']) && $user->two_factor_secret) {
            $secret = decrypt($user->two_factor_secret);
            if ($this->totp->verifyCode($secret, (string) $validated['code'])) {
                $verified = true;
            }
        }

        if (! $verified) {
            return response()->json([
                'message' => 'Please confirm your current password or a valid 6-digit authenticator code to disable 2FA.',
            ], 422);
        }

        $user->two_factor_enabled = false;
        $user->two_factor_secret = null;
        $user->two_factor_recovery_codes = null;
        $user->save();

        return response()->json(['two_factor_enabled' => false]);
    }

    // --- SSO Providers, Redirect & Callback ---
    public function ssoProviders(): JsonResponse
    {
        return response()->json([
            'providers' => $this->sso->providers(),
        ]);
    }

    public function ssoRedirect(Request $request, string $provider): JsonResponse|RedirectResponse
    {
        try {
            $redirect = $this->sso->buildRedirect($provider);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        if ($request->boolean('redirect')) {
            return redirect()->away($redirect['url']);
        }

        return response()->json($redirect);
    }

    public function ssoCallback(Request $request, string $provider): JsonResponse|RedirectResponse
    {
        try {
            $result = $this->sso->authenticateCallback($provider, $request->all());
        } catch (DomainException $e) {
            if ($request->isMethod('get') && ! $request->expectsJson()) {
                $frontend = rtrim((string) config('boxq.frontend_url', 'http://localhost:5173'), '/');

                return redirect()->away($frontend.'/login?sso_error='.urlencode($e->getMessage()));
            }

            return response()->json(['message' => $e->getMessage()], 422);
        }

        $user = $result['user'];
        $plain = $user->generateTokenString();
        /** @var PersonalAccessToken $token */
        $token = $user->tokens()->create([
            'name' => 'sso:'.$provider,
            'token' => hash('sha256', $plain),
            'abilities' => ['*'],
            'expires_at' => now()->addMinutes((int) config('sanctum.expiration')),
        ]);

        $plainTextToken = $token->getKey().'|'.$plain;

        if ($request->isMethod('get') && ! $request->expectsJson()) {
            $frontend = rtrim((string) config('boxq.frontend_url', 'http://localhost:5173'), '/');
            $exchangeCode = Str::random(48);
            Cache::put('sso_exchange:'.$exchangeCode, [
                'token' => $plainTextToken,
                'user_id' => (string) $user->getKey(),
                'provider' => $provider,
            ], now()->addSeconds(60));

            return redirect()->away($frontend.'/login?sso_code='.urlencode($exchangeCode));
        }

        return response()->json([
            'token' => $plainTextToken,
            'user' => new UserResource($user),
            'provider' => $provider,
        ]);
    }

    public function exchangeSsoCode(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'min:16', 'max:128'],
        ]);

        $payload = Cache::pull('sso_exchange:'.$validated['code']);
        if (! is_array($payload) || empty($payload['token']) || empty($payload['user_id'])) {
            return response()->json(['message' => 'SSO login code is invalid or has expired.'], 422);
        }

        $user = User::query()->find($payload['user_id']);
        if (! $user || $user->is_active === false) {
            return response()->json(['message' => 'User account is unavailable.'], 403);
        }

        return response()->json([
            'token' => $payload['token'],
            'user' => new UserResource($user),
            'provider' => $payload['provider'] ?? 'sso',
        ]);
    }

    // --- Sessions & Device Management ---
    public function sessions(Request $request): JsonResponse
    {
        $user = $request->user();
        $currentId = (string) ($user->currentAccessToken()?->getKey() ?? '');

        $tokens = PersonalAccessToken::query()
            ->where('tokenable_id', (string) $user->getKey())
            ->orderBy('last_used_at', 'desc')
            ->get()
            ->map(fn (PersonalAccessToken $t) => [
                'id' => (string) $t->getKey(),
                'name' => $t->name,
                'abilities' => $t->abilities ?? ['*'],
                'last_used_at' => $t->last_used_at,
                'created_at' => $t->created_at,
                'is_current' => (string) $t->getKey() === $currentId,
            ])
            ->values();

        return response()->json($tokens);
    }

    public function revokeSession(Request $request, string $tokenId): JsonResponse
    {
        PersonalAccessToken::query()
            ->where('_id', $tokenId)
            ->where('tokenable_id', (string) $request->user()->getKey())
            ->delete();

        return response()->json(null, 204);
    }

    public function revokeOtherSessions(Request $request): JsonResponse
    {
        $user = $request->user();
        $currentId = (string) ($user->currentAccessToken()?->getKey() ?? '');

        $deleted = PersonalAccessToken::query()
            ->where('tokenable_id', (string) $user->getKey())
            ->where('_id', '!=', $currentId)
            ->delete();

        return response()->json(['revoked' => $deleted]);
    }

    // --- Granular Permissions ---
    public function permissionsCatalog(Request $request): JsonResponse
    {
        if ($request->user()->isVendor()) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        return response()->json([
            'permissions' => PermissionRegistry::ALL,
            'role_defaults' => [
                'employee' => PermissionRegistry::defaultsForRole(User::ROLE_EMPLOYEE),
                'manager' => PermissionRegistry::defaultsForRole(User::ROLE_MANAGER),
                'vp' => PermissionRegistry::defaultsForRole(User::ROLE_VP),
                'finance' => PermissionRegistry::defaultsForRole(User::ROLE_FINANCE),
                'admin' => PermissionRegistry::defaultsForRole(User::ROLE_ADMIN),
            ],
        ]);
    }

    public function updateUserPermissions(Request $request, User $user): JsonResponse
    {
        if (! $request->user()->isAdmin()) {
            return response()->json(['message' => 'Admin only.'], 403);
        }

        $validated = $request->validate([
            'permissions' => ['required', 'array'],
            'permissions.*' => ['string', 'in:'.implode(',', PermissionRegistry::ALL)],
        ]);

        $user->permissions = array_values(array_unique($validated['permissions']));
        $user->save();

        return response()->json(['user_id' => (string) $user->getKey(), 'permissions' => $user->permissions]);
    }

    // --- Multi-Entity Management ---
    public function listEntities(Request $request): JsonResponse
    {
        if ($request->user()->isVendor()) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        return response()->json(Entity::query()->orderBy('name')->get());
    }

    public function storeEntity(Request $request): JsonResponse
    {
        if (! $request->user()->hasPermission('entities.manage')) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:20'],
            'name' => ['required', 'string', 'max:150'],
            'legal_name' => ['required', 'string', 'max:255'],
            'tax_id' => ['nullable', 'string', 'max:100'],
            'base_currency' => ['required', 'string', 'in:USD,IDR,SGD,EUR,GBP'],
            'default_tax_rate' => ['nullable', 'numeric', 'min:0', 'max:1'],
            'address' => ['nullable', 'string', 'max:500'],
        ]);

        $entity = Entity::updateOrCreate(
            ['code' => strtoupper(trim((string) $validated['code']))],
            [
                ...$validated,
                'code' => strtoupper(trim((string) $validated['code'])),
                'default_tax_rate' => (float) ($validated['default_tax_rate'] ?? 0.11),
                'is_active' => true,
            ]
        );

        return response()->json($entity, 201);
    }

    // --- Audit Export & PDPA / GDPR Controls ---
    public function exportAuditLogs(Request $request): JsonResponse
    {
        if (! $request->user()->hasPermission('audit.export')) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $logs = AuditLog::query()
            ->orderBy('created_at', 'desc')
            ->limit(2000)
            ->get()
            ->toArray();

        $jsonPayload = json_encode($logs, JSON_UNESCAPED_SLASHES);

        return response()->json([
            'generated_at' => now()->toISOString(),
            'record_count' => count($logs),
            'sha256_manifest' => hash('sha256', (string) $jsonPayload),
            'records' => $logs,
        ]);
    }

    public function myPersonalData(Request $request): JsonResponse
    {
        $user = $request->user();
        $reqs = Requisition::query()
            ->where('user_id', (string) $user->getKey())
            ->orderBy('created_at', 'desc')
            ->limit(500)
            ->get(['_id', 'department', 'status', 'total_price', 'currency', 'created_at']);

        return response()->json([
            'exported_at' => now()->toISOString(),
            'compliance_standard' => 'PDPA / GDPR Subject Access Request',
            'profile' => [
                'id' => (string) $user->getKey(),
                'name' => $user->name,
                'email' => $user->email,
                'department' => $user->department,
                'role' => $user->role,
                'created_at' => $user->created_at,
            ],
            'requisitions_count' => $reqs->count(),
            'requisitions' => $reqs,
        ]);
    }

    public function anonymizeUser(Request $request, User $user): JsonResponse
    {
        if (! $request->user()->isAdmin()) {
            return response()->json(['message' => 'Admin only.'], 403);
        }

        if ((string) $user->getKey() === (string) $request->user()->getKey()) {
            return response()->json(['message' => 'You cannot anonymize your own active admin account.'], 422);
        }

        $anonId = substr((string) $user->getKey(), -8);
        $user->name = 'Anonymized User #'.$anonId;
        $user->email = 'anonymized_'.$anonId.'@redacted.local';
        $user->is_active = false;
        $user->avatar = null;
        $user->preferences = [];
        $user->save();

        PersonalAccessToken::query()->where('tokenable_id', (string) $user->getKey())->delete();

        return response()->json([
            'message' => 'User PII anonymized in accordance with PDPA/GDPR while preserving financial ledger integrity.',
            'user_id' => (string) $user->getKey(),
        ]);
    }
}
