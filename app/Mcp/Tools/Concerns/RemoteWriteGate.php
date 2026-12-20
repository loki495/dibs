<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Concerns;

use App\Services\RemoteMcp\OAuthStore;
use App\Services\RemoteMcp\RemoteMcpConfig;
use Illuminate\Support\Facades\Date;
use Laravel\Mcp\Response;

/**
 * Gates a remote write tool on DIBS_MCP_WRITE_ENABLED and the token's dibs:write scope, which
 * AuthenticateRemoteMcp puts on the request. shouldRegister hides the tool from tools/list and makes
 * tools/call refuse it as unknown; refuseWithoutScope checks again on every call and refuseOverRate
 * counts the shared write rate limit once the call has passed validation.
 */
trait RemoteWriteGate
{
    public function shouldRegister(): bool
    {
        return self::writeAllowed();
    }

    private static function writeAllowed(): bool
    {
        $scopes = request()->attributes->get('remote_mcp.scopes');

        return RemoteMcpConfig::writeEnabled() && is_array($scopes) && in_array(RemoteMcpConfig::SCOPE_WRITE, $scopes, true);
    }

    /** An error response when this call's token or configuration does not allow writes, else null. */
    private function refuseWithoutScope(): ?Response
    {
        return self::writeAllowed() ? null : Response::error('Remote writes need a token with the dibs:write scope while remote writes are enabled.');
    }

    /** An error response when the shared write rate limit is spent, else null after counting this call. */
    private function refuseOverRate(OAuthStore $store): ?Response
    {
        if ($store->reserveWrite(Date::now()->getTimestamp())) {
            return null;
        }

        return Response::error('Remote write rate limit reached: at most '.RemoteMcpConfig::writeRateLimit().' write calls per '.(OAuthStore::WRITE_RATE_WINDOW / 60).' minutes. Try again later.');
    }
}
