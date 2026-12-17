<?php

namespace App\Http\Controllers;

use App\Models\IntegrationConnection;
use App\Models\PersonalAccessToken;
use App\Models\WebhookEndpoint;
use App\Services\ErpSyncService;
use App\Services\WebhookDispatcher;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class IntegrationController extends Controller
{
    public function __construct(
        private readonly WebhookDispatcher $webhooks,
        private readonly ErpSyncService $erpSync
    ) {}

    public function health(): JsonResponse
    {
        $dbOk = true;
        try {
            DB::connection('mongodb')->getMongoDB()->command(['ping' => 1]);
        } catch (Throwable $e) {
            $dbOk = false;
            Log::error('MongoDB health check failed.', ['error' => $e->getMessage()]);
        }

        $cacheOk = true;
        try {
            Cache::put('boxq:health', 'ok', 10);
            $cacheOk = Cache::get('boxq:health') === 'ok';
        } catch (Throwable) {
            $cacheOk = false;
        }

        return response()->json([
            'status' => $dbOk && $cacheOk ? 'healthy' : 'degraded',
            'timestamp' => now()->toISOString(),
            'checks' => [
                'mongodb' => ['ok' => $dbOk],
                'cache' => ['ok' => $cacheOk],
            ],
        ], $dbOk ? 200 : 503);
    }

    // --- Webhooks & Slack/Teams ---
    public function listWebhooks(Request $request): JsonResponse
    {
        if (! $request->user()->hasPermission('integrations.manage')) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        return response()->json([
            'available_events' => WebhookEndpoint::EVENTS,
            'endpoints' => WebhookEndpoint::query()->orderBy('created_at', 'desc')->get(),
        ]);
    }

    public function storeWebhook(Request $request): JsonResponse
    {
        if (! $request->user()->hasPermission('integrations.manage')) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'url' => ['required', 'url', 'max:1000'],
            'channel_type' => ['required', 'string', 'in:generic,slack,teams'],
            'events' => ['required', 'array', 'min:1'],
            'events.*' => ['string', 'in:'.implode(',', WebhookEndpoint::EVENTS)],
        ]);

        try {
            $this->webhooks->assertSafeUrl((string) $validated['url']);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $secret = 'whsec_'.Str::random(32);

        $endpoint = WebhookEndpoint::create([
            'name' => strip_tags((string) $validated['name']),
            'url' => $validated['url'],
            'channel_type' => $validated['channel_type'],
            'secret' => $secret,
            'events' => array_values(array_unique($validated['events'])),
            'is_active' => true,
            'created_by' => (string) $request->user()->getKey(),
        ]);

        return response()->json([
            'endpoint' => $endpoint,
            'signing_secret' => $secret,
        ], 201);
    }

    public function deleteWebhook(Request $request, WebhookEndpoint $webhook): JsonResponse
    {
        if (! $request->user()->hasPermission('integrations.manage')) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }
        $webhook->delete();

        return response()->json(null, 204);
    }

    public function testWebhook(Request $request, WebhookEndpoint $webhook): JsonResponse
    {
        if (! $request->user()->hasPermission('integrations.manage')) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $result = $this->webhooks->sendToEndpoint($webhook, 'test.ping', [
            'summary' => 'Test webhook ping from BoxQ triggered by '.$request->user()->name,
        ]);

        return response()->json($result);
    }

    // --- Accounting / ERP Connections ---
    public function listErp(Request $request): JsonResponse
    {
        if (! $request->user()->hasPermission('integrations.manage')) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        return response()->json([
            'supported_providers' => IntegrationConnection::PROVIDERS,
            'connections' => IntegrationConnection::query()->orderBy('created_at', 'desc')->get(),
        ]);
    }

    public function storeErp(Request $request): JsonResponse
    {
        if (! $request->user()->hasPermission('integrations.manage')) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $validated = $request->validate([
            'provider' => ['required', 'string', 'in:'.implode(',', IntegrationConnection::PROVIDERS)],
            'name' => ['required', 'string', 'max:150'],
            'base_url' => ['nullable', 'url', 'max:500'],
            'company_id' => ['nullable', 'string', 'max:150'],
            'api_key' => ['nullable', 'string', 'max:500'],
        ]);

        $conn = IntegrationConnection::updateOrCreate(
            ['provider' => $validated['provider'], 'name' => strip_tags((string) $validated['name'])],
            [
                'base_url' => $validated['base_url'] ?? null,
                'company_id' => $validated['company_id'] ?? null,
                'credentials_encrypted' => ! empty($validated['api_key']) ? encrypt($validated['api_key']) : null,
                'is_active' => true,
                'created_by' => (string) $request->user()->getKey(),
            ]
        );

        return response()->json($conn, 201);
    }

    public function syncErp(Request $request, IntegrationConnection $connection): JsonResponse
    {
        if (! $request->user()->hasPermission('integrations.manage')) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        return response()->json($this->erpSync->sync($connection));
    }

    // --- Public REST API v1 Scoped API Keys ---
    public function listApiKeys(Request $request): JsonResponse
    {
        if (! $request->user()->hasPermission('integrations.manage')) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $keys = PersonalAccessToken::query()
            ->where('tokenable_id', (string) $request->user()->getKey())
            ->where('name', 'like', 'api_key:%')
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(fn (PersonalAccessToken $t) => [
                'id' => (string) $t->getKey(),
                'name' => $t->name,
                'abilities' => $t->abilities ?? [],
                'last_used_at' => $t->last_used_at,
                'expires_at' => $t->expires_at,
                'created_at' => $t->created_at,
            ])
            ->values();

        return response()->json($keys);
    }

    public function revokeApiKey(Request $request, string $tokenId): JsonResponse
    {
        if (! $request->user()->hasPermission('integrations.manage')) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        PersonalAccessToken::query()
            ->where('_id', $tokenId)
            ->where('tokenable_id', (string) $request->user()->getKey())
            ->where('name', 'like', 'api_key:%')
            ->delete();

        return response()->json(null, 204);
    }

    public function createApiKey(Request $request): JsonResponse
    {
        if (! $request->user()->hasPermission('integrations.manage')) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'abilities' => ['nullable', 'array'],
            'abilities.*' => ['string', 'in:v1:read,v1:write'],
        ]);

        $user = $request->user();
        $plain = $user->generateTokenString();
        /** @var PersonalAccessToken $token */
        $token = $user->tokens()->create([
            'name' => 'api_key:'.strip_tags((string) $validated['name']),
            'token' => hash('sha256', $plain),
            'abilities' => $validated['abilities'] ?? ['v1:read'],
            'expires_at' => now()->addYear(),
        ]);

        return response()->json([
            'id' => (string) $token->getKey(),
            'name' => $token->name,
            'abilities' => $token->abilities,
            'plain_text_token' => $token->getKey().'|'.$plain,
        ], 201);
    }
}
