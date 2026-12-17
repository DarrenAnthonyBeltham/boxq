<?php

namespace App\Services;

use App\Models\WebhookEndpoint;
use DomainException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class WebhookDispatcher
{
    public function assertSafeUrl(string $url): void
    {
        $parts = parse_url($url);
        if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            throw new DomainException('Webhook URL is invalid.');
        }

        $scheme = strtolower((string) $parts['scheme']);
        $allowedSchemes = app()->environment('production') ? ['https'] : ['https', 'http'];
        if (! in_array($scheme, $allowedSchemes, true)) {
            throw new DomainException('Webhook URL must use HTTPS.');
        }

        $host = strtolower(trim((string) $parts['host'], '[]'));
        if (in_array($host, ['localhost', '127.0.0.1', '::1', '0.0.0.0', 'metadata.google.internal'], true) || str_ends_with($host, '.local')) {
            throw new DomainException('Webhook URL cannot target local or internal hosts.');
        }

        $ips = [];
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ips[] = $host;
        } else {
            $resolved = @gethostbynamel($host);
            if (is_array($resolved)) {
                $ips = $resolved;
            }
        }

        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw new DomainException('Webhook URL resolves to a private or reserved IP address.');
            }
        }
    }

    /**
     * Dispatch a domain event to all active subscribed webhook endpoints.
     *
     * @param  array<string, mixed>  $data
     */
    public function dispatchEvent(string $event, array $data): void
    {
        try {
            $endpoints = WebhookEndpoint::query()
                ->where('is_active', true)
                ->get()
                ->filter(fn (WebhookEndpoint $ep) => in_array($event, (array) ($ep->events ?? []), true));

            foreach ($endpoints as $endpoint) {
                $this->sendToEndpoint($endpoint, $event, $data);
            }
        } catch (Throwable $e) {
            Log::warning('Failed to dispatch domain webhook event.', [
                'event' => $event,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function signPayload(string $payloadJson, string $secret, int $timestamp): string
    {
        return hash_hmac('sha256', $timestamp.'.'.$payloadJson, $secret);
    }

    /**
     * Format payload for generic REST webhooks, Slack Block Kit, or Microsoft Teams cards.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function formatPayload(string $channelType, string $event, array $data): array
    {
        if ($channelType === 'slack') {
            return [
                'text' => "[BoxQ] *{$event}*: ".($data['summary'] ?? json_encode($data)),
                'blocks' => [
                    [
                        'type' => 'section',
                        'text' => [
                            'type' => 'mrkdwn',
                            'text' => "*BoxQ Event:* `{$event}`\n".($data['summary'] ?? ''),
                        ],
                    ],
                ],
            ];
        }

        if ($channelType === 'teams') {
            return [
                '@type' => 'MessageCard',
                '@context' => 'http://schema.org/extensions',
                'summary' => "BoxQ: {$event}",
                'themeColor' => '0D6EFD',
                'title' => "BoxQ Notification: {$event}",
                'text' => (string) ($data['summary'] ?? json_encode($data)),
            ];
        }

        return [
            'event' => $event,
            'timestamp' => now()->toISOString(),
            'data' => $data,
        ];
    }

    /**
     * Deliver a single webhook with HMAC-SHA256 signature.
     *
     * @param  array<string, mixed>  $data
     * @return array{ok: bool, status_code: int, error: ?string}
     */
    public function sendToEndpoint(WebhookEndpoint $endpoint, string $event, array $data): array
    {
        try {
            $this->assertSafeUrl((string) $endpoint->url);
        } catch (DomainException $e) {
            return ['ok' => false, 'status_code' => 0, 'error' => $e->getMessage()];
        }

        $payload = $this->formatPayload((string) ($endpoint->channel_type ?: 'generic'), $event, $data);
        $json = (string) json_encode($payload, JSON_UNESCAPED_SLASHES);
        $timestamp = time();
        $signature = $endpoint->secret ? $this->signPayload($json, (string) $endpoint->secret, $timestamp) : '';

        try {
            $response = Http::timeout(10)
                ->withHeaders([
                    'Content-Type' => 'application/json',
                    'X-BoxQ-Event' => $event,
                    'X-BoxQ-Timestamp' => (string) $timestamp,
                    'X-BoxQ-Signature' => $signature,
                ])
                ->withBody($json, 'application/json')
                ->post((string) $endpoint->url);

            $endpoint->last_status_code = $response->status();
            $endpoint->last_triggered_at = now();
            $endpoint->save();

            return [
                'ok' => $response->successful(),
                'status_code' => $response->status(),
                'error' => $response->successful() ? null : 'Webhook endpoint responded with HTTP '.$response->status().'.',
            ];
        } catch (Throwable $e) {
            Log::warning('Webhook delivery failed.', ['url' => $endpoint->url, 'error' => $e->getMessage()]);

            return ['ok' => false, 'status_code' => 0, 'error' => 'Webhook delivery failed.'];
        }
    }
}
