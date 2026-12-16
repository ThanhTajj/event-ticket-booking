<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateSepayWebhook
{
    public function handle(Request $request, Closure $next): Response
    {
        $expectedApiKey = trim((string) config('services.sepay.api_key'));
        $authorization = (string) $request->header('Authorization');

        if (
            ! (bool) config('services.sepay.enabled')
            || $expectedApiKey === ''
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Webhook is not configured.',
            ], 503);
        }

        $prefix = 'Apikey ';
        if (
            ! \str_starts_with($authorization, $prefix)
            || ! hash_equals($expectedApiKey, substr($authorization, strlen($prefix)))
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized.',
            ], 401);
        }

        return $next($request);
    }
}
