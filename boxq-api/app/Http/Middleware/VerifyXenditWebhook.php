<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class VerifyXenditWebhook
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('services.xendit.webhook_token');
        $provided = (string) $request->header('x-callback-token');

        if ($expected === '' || $provided === '' || ! hash_equals($expected, $provided)) {
            Log::warning('Rejected Xendit webhook with invalid callback token', [
                'ip' => $request->ip(),
            ]);

            return response()->json(['message' => 'Unauthorized Webhook Signature'], 403);
        }

        return $next($request);
    }
}
