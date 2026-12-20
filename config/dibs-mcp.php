<?php

declare(strict_types=1);

/*
 * The remote (HTTPS) MCP connector: OAuth 2.1 with PKCE S256 and passphrase approval in front of a
 * Streamable HTTP endpoint at <public_base_url>/mcp. Every MCP and OAuth path answers 404 unless
 * enabled is true, public_base_url is a valid origin and passphrase_hash is a password_hash() value
 * (App\Services\RemoteMcp\RemoteMcpConfig::enabled). Create the hash with `php artisan dibs:mcp:passphrase-hash`.
 */
return [
    'enabled' => (bool) env('DIBS_MCP_ENABLED', false),

    // The public origin only (scheme, host, optional port; no path), e.g. https://dibs.example.com.
    // http is accepted for localhost and 127.0.0.1 only.
    'public_base_url' => env('DIBS_MCP_PUBLIC_BASE_URL', ''),

    'passphrase_hash' => env('DIBS_MCP_PASSPHRASE_HASH', ''),

    // Offer the dibs:write scope on the approval form. Off by default.
    'write_enabled' => (bool) env('DIBS_MCP_WRITE_ENABLED', false),

    // Comma-separated exact redirect URIs a client may register. Empty means Claude's two callbacks.
    'allowed_redirect_uris' => env('DIBS_MCP_ALLOWED_REDIRECT_URIS', ''),

    'access_token_ttl' => env('DIBS_MCP_ACCESS_TOKEN_TTL', 3600),
    'refresh_token_ttl' => env('DIBS_MCP_REFRESH_TOKEN_TTL', 2592000),

    // Requests per rolling 60 seconds to /mcp, and write tool calls per rolling 10 minutes, across all clients.
    'rate_limit' => env('DIBS_MCP_RATE_LIMIT', 60),
    'write_rate_limit' => env('DIBS_MCP_WRITE_RATE_LIMIT', 10),

    // Directory of the OAuth store (oauth.sqlite, hashes only), created 0700 with the file 0600.
    // Kept apart from the workspace database so it is never exported, restored or mirrored.
    'state_dir' => env('DIBS_MCP_STATE_DIR', storage_path('mcp')),
];
