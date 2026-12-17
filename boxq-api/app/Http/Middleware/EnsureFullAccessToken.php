<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ensures scoped REST API keys (e.g. ['v1:read']) cannot access internal SPA routes.
 */
class EnsureFullAccessToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $token = $user?->currentAccessToken();

        if ($token && ! $token->can('*')) {
            return response()->json([
                'message' => 'Scoped API keys are restricted to /api/v1 endpoints.',
            ], 403);
        }

        return $next($request);
    }
}
