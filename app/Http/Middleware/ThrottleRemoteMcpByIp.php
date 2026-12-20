<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\RemoteMcp\OAuthStore;
use App\Services\RemoteMcp\RemoteMcpConfig;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * Per-client-IP limits on the remote MCP connector's OAuth endpoints (`remote-mcp.ip:oauth` or
 * `remote-mcp.ip:register`), so one address cannot use up the store's global registration and
 * pending-request caps. Counts live in the OAuth store; a disabled connector passes straight through.
 */
class ThrottleRemoteMcpByIp
{
    public function __construct(private readonly OAuthStore $store) {}

    public function handle(Request $request, Closure $next, string $bucket): Response
    {
        if (! RemoteMcpConfig::enabled()) {
            return $next($request);
        }
        [$limit, $window] = match ($bucket) {
            'register' => [RemoteMcpConfig::registerIpLimit(), 3600],
            default => [RemoteMcpConfig::oauthIpLimit(), 600],
        };
        if (! $this->store->reserveForIp($bucket, self::clientIp($request), $limit, $window, Date::now()->getTimestamp())) {
            return new JsonResponse(['error' => 'rate_limited'], 429, ['Retry-After' => (string) $window, 'Cache-Control' => 'no-store']);
        }

        return $next($request);
    }

    public static function clientIp(Request $request): string
    {
        $header = RemoteMcpConfig::clientIpHeader();
        $peer = (string) $request->server('REMOTE_ADDR');
        // Only the edge proxy may name the client: a peer that reaches the app directly could vary the header per request.
        if ($header !== '' && $peer !== '' && IpUtils::checkIp($peer, config('dibs.trusted_proxies'))) {
            $value = trim((string) $request->header($header));
            if (filter_var($value, FILTER_VALIDATE_IP) !== false) {
                return $value;
            }
        }

        return $request->ip() ?? 'unknown';
    }
}
