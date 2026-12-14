<?php

namespace App\Services;

use App\Models\WebhookEndpoint;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class WebhookDispatcher
{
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
                'error' => $response->successful() ? null : substr($response->body(), 0, 200),
            ];
        } catch (Throwable $e) {
            Log::warning('Webhook delivery failed.', ['url' => $endpoint->url, 'error' => $e->getMessage()]);

            return ['ok' => false, 'status_code' => 0, 'error' => $e->getMessage()];
        }
    }
}
