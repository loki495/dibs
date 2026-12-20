<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\RemoteMcp\OAuthServer;
use App\Services\RemoteMcp\OAuthStore;
use App\Services\RemoteMcp\RemoteMcpConfig;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The transport gate in front of the remote MCP endpoint (routes/ai.php). In order: 404 while the
 * connector is disabled, 403 for any request carrying an Origin header (no browser page may call it),
 * 401 without a live access token, 429 over the global request limit, 415 for a non-JSON POST and
 * 413 over MAX_BODY_BYTES. A request that passes carries the token's client id and scope in the
 * `remote_mcp.client_id` and `remote_mcp.scopes` request attributes.
 */
class AuthenticateRemoteMcp
{
    public const int MAX_BODY_BYTES = 65536;

    public function __construct(
        private readonly OAuthServer $server,
        private readonly OAuthStore $store,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! RemoteMcpConfig::enabled()) {
            return $this->json(404, 'not_found');
        }
        if ($request->headers->has('Origin')) {
            return $this->json(403, 'origin_not_allowed');
        }

        $authorization = $request->header('Authorization');
        $identity = $this->server->authenticate($authorization);
        if ($identity === null) {
            $challenge = 'Bearer resource_metadata="'.RemoteMcpConfig::baseUrl().'/.well-known/oauth-protected-resource"';
            if (is_string($authorization) && $authorization !== '') {
                $challenge .= ', error="invalid_token"';
            }

            return $this->json(401, 'invalid_token', ['WWW-Authenticate' => $challenge]);
        }

        if (! $request->isMethod('POST')) {
            return $next($request);
        }
        if (! $this->store->reserveRequest(microtime(true))) {
            return $this->json(429, 'rate_limited', ['Retry-After' => '60']);
        }
        if (strtolower(trim(explode(';', (string) $request->header('Content-Type'))[0])) !== 'application/json') {
            return $this->json(415, 'unsupported_media_type');
        }
        if (strlen($request->getContent()) > self::MAX_BODY_BYTES) {
            return $this->json(413, 'input_too_large');
        }

        $request->attributes->set('remote_mcp.client_id', $identity['client_id']);
        $request->attributes->set('remote_mcp.scopes', explode(' ', $identity['scope']));

        return $next($request);
    }

    /** @param array<string, string> $headers */
    private function json(int $status, string $error, array $headers = []): JsonResponse
    {
        return new JsonResponse(['error' => $error], $status, $headers + ['Cache-Control' => 'no-store']);
    }
}
