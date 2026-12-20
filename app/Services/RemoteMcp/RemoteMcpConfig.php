<?php

declare(strict_types=1);

namespace App\Services\RemoteMcp;

/**
 * Validated view of config/dibs-mcp.php for the remote MCP connector, read on every call so a test or
 * a config change takes effect without rebuilding anything. Ported from Sessioneer's McpConfig.
 */
final class RemoteMcpConfig
{
    public const string SCOPE_READ = 'dibs:read';

    public const string SCOPE_WRITE = 'dibs:write';

    /** @var list<string> */
    private const array DEFAULT_ALLOWED_REDIRECT_URIS = ['https://claude.ai/api/mcp/auth_callback', 'https://claude.com/api/mcp/auth_callback'];

    public static function enabled(): bool
    {
        if (config('dibs-mcp.enabled') !== true) {
            return false;
        }
        if (self::baseUrl() === '') {
            return false;
        }
        $hash = config('dibs-mcp.passphrase_hash');

        return is_string($hash) && str_starts_with($hash, '$');
    }

    public static function passphraseHash(): string
    {
        $hash = config('dibs-mcp.passphrase_hash');

        return is_string($hash) ? $hash : '';
    }

    public static function writeEnabled(): bool
    {
        return config('dibs-mcp.write_enabled') === true && self::enabled();
    }

    /** @return list<string> */
    public static function scopesSupported(): array
    {
        return self::writeEnabled() ? [self::SCOPE_READ, self::SCOPE_WRITE] : [self::SCOPE_READ];
    }

    public static function baseUrl(): string
    {
        $url = config('dibs-mcp.public_base_url');
        if (! is_string($url) || $url === '') {
            return '';
        }
        $url = rtrim($url, '/');
        $parts = parse_url($url);
        if (! is_array($parts)) {
            return '';
        }
        $scheme = $parts['scheme'] ?? null;
        $host = $parts['host'] ?? null;
        if (! is_string($scheme) || ! is_string($host)) {
            return '';
        }
        $local = $scheme === 'http' && in_array($host, ['localhost', '127.0.0.1'], true);
        if ($scheme !== 'https' && ! $local) {
            return '';
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return '';
        }
        $path = $parts['path'] ?? '';
        if ($path !== '' && $path !== '/') {
            return '';
        }

        return $url;
    }

    public static function resource(): string
    {
        return self::baseUrl().'/mcp';
    }

    /** The scheme://host[:port] an authorize form submission's Origin header must match. */
    public static function baseOrigin(): string
    {
        $parts = parse_url(self::baseUrl());
        if (! is_array($parts)) {
            return '';
        }
        $origin = ($parts['scheme'] ?? '').'://'.($parts['host'] ?? '');
        if (isset($parts['port'])) {
            $origin .= ':'.$parts['port'];
        }

        return $origin;
    }

    /** @return list<string> */
    public static function allowedRedirectUris(): array
    {
        $raw = config('dibs-mcp.allowed_redirect_uris');
        if (! is_string($raw) || trim($raw) === '') {
            return self::DEFAULT_ALLOWED_REDIRECT_URIS;
        }
        $uris = [];
        foreach (explode(',', $raw) as $uri) {
            $uri = trim($uri);
            if ($uri !== '') {
                $uris[] = $uri;
            }
        }

        return $uris;
    }

    public static function accessTtl(): int
    {
        return self::clampedInt('access_token_ttl', 3600, 60, 86400);
    }

    public static function refreshTtl(): int
    {
        return self::clampedInt('refresh_token_ttl', 2592000, 3600, 7776000);
    }

    public static function rateLimit(): int
    {
        return self::clampedInt('rate_limit', 60, 1, 600);
    }

    public static function writeRateLimit(): int
    {
        return self::clampedInt('write_rate_limit', 10, 1, 100);
    }

    public static function oauthIpLimit(): int
    {
        return self::clampedInt('oauth_ip_limit', 60, 1, 1000);
    }

    public static function registerIpLimit(): int
    {
        return self::clampedInt('register_ip_limit', 5, 1, 100);
    }

    public static function clientIpHeader(): string
    {
        $header = config('dibs-mcp.client_ip_header');

        return is_string($header) ? trim($header) : '';
    }

    public static function stateDir(): string
    {
        $dir = config('dibs-mcp.state_dir');

        return is_string($dir) && $dir !== '' ? $dir : storage_path('mcp');
    }

    private static function clampedInt(string $key, int $default, int $min, int $max): int
    {
        $value = config('dibs-mcp.'.$key);
        if (is_int($value)) {
            $value = (string) $value;
        }

        return is_string($value) && ctype_digit($value) ? max($min, min($max, (int) $value)) : $default;
    }
}
