<?php

namespace App\Http\Middleware;

use App\Services\Security\HmacSigningService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifyHmacSignature
{
    public function __construct(
        private readonly HmacSigningService $hmacSigningService
    ) {
    }

    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $verification = $this->hmacSigningService->verifyRequest($request);

        if (! $verification['ok']) {
            return response()->json([
                'message' => $verification['message'],
                'error_code' => $verification['error_code'],
                'server_time' => $verification['server_time'],
            ], 403)->header('X-Server-Time', (string) $verification['server_time']);
        }

        /** @var Response $response */
        $response = $next($request);
        $response->headers->set('X-Server-Time', (string) now()->timestamp);

        return $response;
    }
}
