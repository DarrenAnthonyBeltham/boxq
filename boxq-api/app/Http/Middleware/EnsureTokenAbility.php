<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureTokenAbility
{
    public function handle(Request $request, Closure $next, string $ability): Response
    {
        $user = $request->user();

        if (! $user || ! $user->tokenCan($ability)) {
            return response()->json([
                'message' => "Access denied: API token lacks required ability '{$ability}'.",
            ], 403);
        }

        return $next($request);
    }
}
