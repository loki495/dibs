<?php

declare(strict_types=1);

use App\Services\RemoteMcp\OAuthServer;
use App\Services\RemoteMcp\OAuthStore;
use App\Services\RemoteMcp\RemoteMcpConfig;
use Illuminate\Support\Facades\File;

/*
 * The remote MCP connector's OAuth 2.1 flow (ported with Sessioneer's tests): config validation,
 * the disabled 404, metadata, client registration and its limits, the authorize form and submit,
 * passphrase lockout, PKCE S256 code exchange, code replay revoking its tokens, refresh rotation
 * and reuse revoking the family, bearer authentication, and only hashes reaching the store.
 * The store lives in a per-test temp directory; time is frozen and moved with travel().
 */

const OAUTH_BASE = 'https://dibs.example';
const OAUTH_REDIRECT = 'https://client.example/callback';
const OAUTH_REDIRECT_2 = 'https://client.example/cb2';
const OAUTH_REDIRECT_Q = 'https://client.example/callback?x=1';
const OAUTH_PASSPHRASE = 'the-correct-passphrase';
const OAUTH_VERIFIER = 'verifier-ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-._~';

function oauthB64url(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

/** @return array<string, string> */
function oauthRedirectQuery(array $result): array
{
    parse_str((string) parse_url($result['_location'], PHP_URL_QUERY), $out);

    return $out;
}

function oauth(): OAuthServer
{
    return app(OAuthServer::class);
}

function oauthRegister(string $redirectUri = OAUTH_REDIRECT, ?string $name = null): string
{
    $body = ['redirect_uris' => [$redirectUri]];
    if ($name !== null) {
        $body['client_name'] = $name;
    }
    $result = oauth()->register((string) json_encode($body), 'application/json');
    expect($result['_http'])->toBe(201);

    return $result['client_id'];
}

/** @return array<string, string> */
function oauthQuery(string $clientId, array $overrides = []): array
{
    return array_replace([
        'client_id' => $clientId,
        'redirect_uri' => OAUTH_REDIRECT,
        'response_type' => 'code',
        'code_challenge_method' => 'S256',
        'code_challenge' => oauthB64url(hash('sha256', OAUTH_VERIFIER, true)),
        'state' => 'st1',
    ], $overrides);
}

function oauthRequestId(string $clientId): string
{
    return oauth()->authorizeForm(oauthQuery($clientId))['_view']['request_id'];
}

function oauthSubmit(string $requestId, string $passphrase = OAUTH_PASSPHRASE, string $decision = 'approve', array $extra = []): array
{
    return oauth()->authorizeSubmit(['request_id' => $requestId, 'passphrase' => $passphrase, 'decision' => $decision] + $extra, null);
}

function oauthCode(string $clientId, array $extra = []): string
{
    return oauthRedirectQuery(oauthSubmit(oauthRequestId($clientId), extra: $extra))['code'];
}

function oauthExchange(string $code, string $clientId, array $overrides = []): array
{
    return oauth()->token(array_replace([
        'grant_type' => 'authorization_code',
        'code' => $code,
        'redirect_uri' => OAUTH_REDIRECT,
        'client_id' => $clientId,
        'code_verifier' => OAUTH_VERIFIER,
    ], $overrides), 'application/x-www-form-urlencoded');
}

function oauthRefresh(string $refreshToken, string $clientId): array
{
    return oauth()->token(['grant_type' => 'refresh_token', 'refresh_token' => $refreshToken, 'client_id' => $clientId], 'application/x-www-form-urlencoded');
}

beforeEach(function (): void {
    $this->stateDir = sys_get_temp_dir().'/dibs-test-mcp-'.getmypid().'-'.bin2hex(random_bytes(4));
    config([
        'dibs-mcp.enabled' => true,
        'dibs-mcp.public_base_url' => OAUTH_BASE,
        'dibs-mcp.passphrase_hash' => password_hash(OAUTH_PASSPHRASE, PASSWORD_BCRYPT, ['cost' => 4]),
        'dibs-mcp.write_enabled' => false,
        'dibs-mcp.allowed_redirect_uris' => OAUTH_REDIRECT.','.OAUTH_REDIRECT_2.','.OAUTH_REDIRECT_Q,
        'dibs-mcp.access_token_ttl' => 300,
        'dibs-mcp.refresh_token_ttl' => 3600,
        'dibs-mcp.state_dir' => $this->stateDir,
    ]);
    $this->freezeTime();
});

afterEach(function (): void {
    File::deleteDirectory($this->stateDir);
});

describe('config', function (): void {
    it('is enabled with valid values and reads every setting', function (): void {
        expect(RemoteMcpConfig::enabled())->toBeTrue()
            ->and(RemoteMcpConfig::baseUrl())->toBe(OAUTH_BASE)
            ->and(RemoteMcpConfig::resource())->toBe(OAUTH_BASE.'/mcp')
            ->and(RemoteMcpConfig::allowedRedirectUris())->toBe([OAUTH_REDIRECT, OAUTH_REDIRECT_2, OAUTH_REDIRECT_Q])
            ->and(RemoteMcpConfig::accessTtl())->toBe(300)
            ->and(RemoteMcpConfig::refreshTtl())->toBe(3600)
            ->and(RemoteMcpConfig::stateDir())->toBe($this->stateDir);
    });

    it('falls back to defaults and clamps out-of-range numbers', function (): void {
        config(['dibs-mcp.allowed_redirect_uris' => '', 'dibs-mcp.access_token_ttl' => null, 'dibs-mcp.refresh_token_ttl' => 'x', 'dibs-mcp.rate_limit' => null]);
        expect(RemoteMcpConfig::allowedRedirectUris())->toBe(['https://claude.ai/api/mcp/auth_callback', 'https://claude.com/api/mcp/auth_callback'])
            ->and(RemoteMcpConfig::accessTtl())->toBe(3600)
            ->and(RemoteMcpConfig::refreshTtl())->toBe(2592000)
            ->and(RemoteMcpConfig::rateLimit())->toBe(60);

        config(['dibs-mcp.access_token_ttl' => '10', 'dibs-mcp.refresh_token_ttl' => '99999999', 'dibs-mcp.rate_limit' => '0', 'dibs-mcp.write_rate_limit' => '1000']);
        expect(RemoteMcpConfig::accessTtl())->toBe(60)
            ->and(RemoteMcpConfig::refreshTtl())->toBe(7776000)
            ->and(RemoteMcpConfig::rateLimit())->toBe(1)
            ->and(RemoteMcpConfig::writeRateLimit())->toBe(100);
    });

    it('trims a trailing slash and allows plain http only for localhost', function (string $url, string $expected): void {
        config(['dibs-mcp.public_base_url' => $url]);
        expect(RemoteMcpConfig::baseUrl())->toBe($expected)
            ->and(RemoteMcpConfig::enabled())->toBe($expected !== '');
    })->with([
        'trailing slash' => ['https://example.com/', 'https://example.com'],
        'localhost' => ['http://localhost', 'http://localhost'],
        'loopback' => ['http://127.0.0.1:8095', 'http://127.0.0.1:8095'],
        'path' => ['https://example.com/path', ''],
        'query' => ['https://example.com?q=1', ''],
        'fragment' => ['https://example.com#f', ''],
        'no scheme' => ['example.com', ''],
        'plain http host' => ['http://example.com', ''],
        'credentials' => ['https://user:pass@example.com', ''],
    ]);

    it('is disabled unless enabled is true and the hash looks like a password hash', function (array $override): void {
        config($override);
        expect(RemoteMcpConfig::enabled())->toBeFalse()
            ->and(RemoteMcpConfig::writeEnabled())->toBeFalse();
    })->with([
        'flag off' => [['dibs-mcp.enabled' => false]],
        'hash without $' => [['dibs-mcp.passphrase_hash' => 'no-dollar']],
        'empty hash' => [['dibs-mcp.passphrase_hash' => '']],
        'no base url' => [['dibs-mcp.public_base_url' => '']],
    ]);

    it('offers the write scope only when write is enabled too', function (): void {
        expect(RemoteMcpConfig::scopesSupported())->toBe(['dibs:read']);
        config(['dibs-mcp.write_enabled' => true]);
        expect(RemoteMcpConfig::scopesSupported())->toBe(['dibs:read', 'dibs:write']);
    });
});

it('answers 404 from every entry point while disabled and creates no store', function (): void {
    config(['dibs-mcp.enabled' => false]);
    $notFound = ['_http' => 404, 'error' => 'not_found'];

    expect(oauth()->protectedResourceMetadata())->toBe($notFound)
        ->and(oauth()->authorizationServerMetadata())->toBe($notFound)
        ->and(oauth()->register('{}', 'application/json'))->toBe($notFound)
        ->and(oauth()->authorizeForm(['client_id' => 'x']))->toBe($notFound)
        ->and(oauth()->authorizeSubmit(['request_id' => 'x'], null))->toBe($notFound)
        ->and(oauth()->token([], 'application/x-www-form-urlencoded'))->toBe($notFound)
        ->and(oauth()->authenticate('Bearer anything'))->toBeNull()
        ->and(file_exists(OAuthStore::path()))->toBeFalse();
});

it('publishes protected resource and authorization server metadata', function (): void {
    expect(oauth()->protectedResourceMetadata())->toBe([
        '_http' => 200,
        'resource' => OAUTH_BASE.'/mcp',
        'authorization_servers' => [OAUTH_BASE],
        'scopes_supported' => ['dibs:read'],
        'bearer_methods_supported' => ['header'],
    ])->and(oauth()->authorizationServerMetadata())->toBe([
        '_http' => 200,
        'issuer' => OAUTH_BASE,
        'authorization_endpoint' => OAUTH_BASE.'/oauth/authorize',
        'token_endpoint' => OAUTH_BASE.'/oauth/token',
        'registration_endpoint' => OAUTH_BASE.'/oauth/register',
        'response_types_supported' => ['code'],
        'grant_types_supported' => ['authorization_code', 'refresh_token'],
        'code_challenge_methods_supported' => ['S256'],
        'token_endpoint_auth_methods_supported' => ['none'],
        'scopes_supported' => ['dibs:read'],
    ]);
});

describe('registration', function (): void {
    it('registers a public client with an unguessable id', function (): void {
        $result = oauth()->register((string) json_encode(['redirect_uris' => [OAUTH_REDIRECT], 'client_name' => '  My Client  ']), 'application/json; charset=utf-8');

        expect($result['_http'])->toBe(201)
            ->and($result['client_id'])->toMatch('/^[A-Za-z0-9_-]{22,}$/')
            ->and($result['client_id_issued_at'])->toBe(now()->getTimestamp())
            ->and($result['client_name'])->toBe('My Client')
            ->and($result['redirect_uris'])->toBe([OAUTH_REDIRECT])
            ->and($result['grant_types'])->toBe(['authorization_code', 'refresh_token'])
            ->and($result['response_types'])->toBe(['code'])
            ->and($result['token_endpoint_auth_method'])->toBe('none');
    });

    it('omits client_name when none was given and accepts explicit valid metadata', function (): void {
        $plain = oauth()->register((string) json_encode(['redirect_uris' => [OAUTH_REDIRECT]]), 'application/json');
        $full = oauth()->register((string) json_encode(['redirect_uris' => [OAUTH_REDIRECT], 'token_endpoint_auth_method' => 'none', 'grant_types' => ['refresh_token'], 'response_types' => ['code']]), 'application/json');

        expect($plain)->not->toHaveKey('client_name')
            ->and($full['_http'])->toBe(201);
    });

    it('refuses bad media types, oversize bodies and invalid metadata', function (string $body, ?string $type, int $status, string $error): void {
        expect(oauth()->register($body, $type))->toBe(['_http' => $status, 'error' => $error]);
    })->with([
        'text/plain' => ['{}', 'text/plain', 415, 'unsupported_media_type'],
        'no content type' => ['{}', null, 415, 'unsupported_media_type'],
        'over 8192 bytes' => [(string) json_encode(['redirect_uris' => [OAUTH_REDIRECT], 'pad' => str_repeat('a', 9000)]), 'application/json', 413, 'input_too_large'],
        'malformed' => ['{nope', 'application/json', 400, 'invalid_client_metadata'],
        'list' => ['[1,2]', 'application/json', 400, 'invalid_client_metadata'],
        'scalar' => ['"str"', 'application/json', 400, 'invalid_client_metadata'],
        'no redirect_uris' => ['{}', 'application/json', 400, 'invalid_redirect_uri'],
        'empty redirect_uris' => ['{"redirect_uris":[]}', 'application/json', 400, 'invalid_redirect_uri'],
        'redirect not allowlisted' => ['{"redirect_uris":["https://evil.example/cb"]}', 'application/json', 400, 'invalid_redirect_uri'],
        'non-string redirect' => ['{"redirect_uris":[123]}', 'application/json', 400, 'invalid_redirect_uri'],
        'long client_name' => [(string) json_encode(['redirect_uris' => [OAUTH_REDIRECT], 'client_name' => str_repeat('a', 201)]), 'application/json', 400, 'invalid_client_metadata'],
        'non-string client_name' => [(string) json_encode(['redirect_uris' => [OAUTH_REDIRECT], 'client_name' => 1]), 'application/json', 400, 'invalid_client_metadata'],
        'confidential client' => [(string) json_encode(['redirect_uris' => [OAUTH_REDIRECT], 'token_endpoint_auth_method' => 'client_secret_basic']), 'application/json', 400, 'invalid_client_metadata'],
        'password grant' => [(string) json_encode(['redirect_uris' => [OAUTH_REDIRECT], 'grant_types' => ['authorization_code', 'password']]), 'application/json', 400, 'invalid_client_metadata'],
        'token response type' => [(string) json_encode(['redirect_uris' => [OAUTH_REDIRECT], 'response_types' => ['token']]), 'application/json', 400, 'invalid_client_metadata'],
    ]);

    it('allows 20 registrations per rolling hour', function (): void {
        foreach (range(1, 20) as $_) {
            oauthRegister();
        }
        $body = (string) json_encode(['redirect_uris' => [OAUTH_REDIRECT]]);

        expect(oauth()->register($body, 'application/json'))->toBe(['_http' => 429, 'error' => 'temporarily_unavailable']);
        $this->travel(3601)->seconds();
        expect(oauth()->register($body, 'application/json')['_http'])->toBe(201);
    });

    it('caps stored clients that hold live tokens at 100', function (): void {
        config(['dibs-mcp.refresh_token_ttl' => 7776000]);
        foreach (range(0, 99) as $i) {
            if ($i > 0 && $i % 20 === 0) {
                $this->travel(3601)->seconds();
            }
            $client = oauthRegister();
            expect(oauthExchange(oauthCode($client), $client)['_http'])->toBe(200);
        }
        $this->travel(3601)->seconds();

        expect(oauth()->register((string) json_encode(['redirect_uris' => [OAUTH_REDIRECT]]), 'application/json'))
            ->toBe(['_http' => 429, 'error' => 'temporarily_unavailable']);
    });

    it('drops clients that were never authorized after an hour', function (): void {
        config(['dibs-mcp.refresh_token_ttl' => 86400]);
        $authorized = oauthRegister();
        $tokens = oauthExchange(oauthCode($authorized), $authorized);
        oauthRegister();
        $pending = oauthRegister();
        $this->travel(3001)->seconds();
        oauthRequestId($pending);
        $this->travel(600)->seconds();
        oauthRegister();

        $clients = (new PDO('sqlite:'.OAuthStore::path()))->query('SELECT client_id FROM clients')->fetchAll(PDO::FETCH_COLUMN);
        expect($clients)->toHaveCount(3)
            ->toContain($authorized, $pending)
            ->and(oauthRefresh($tokens['refresh_token'], $authorized)['_http'])->toBe(200);
    });
});

describe('authorize form', function (): void {
    it('renders the approval form with framing blocked', function (): void {
        $form = oauth()->authorizeForm(oauthQuery(oauthRegister(name: 'My Client')));

        expect($form['_http'])->toBe(200)
            ->and($form['_view']['request_id'])->toBeString()->not->toBe('')
            ->and($form['_view']['client_name'])->toBe('My Client')
            ->and($form['_view']['redirect_host'])->toBe('client.example')
            ->and($form['_view']['write_offered'])->toBeFalse()
            ->and($form['_view']['error'])->toBeNull()
            ->and($form['_headers']['X-Frame-Options'])->toBe('DENY')
            ->and($form['_headers']['Content-Security-Policy'])->toContain("frame-ancestors 'none'");
    });

    it('accepts a missing state, a matching resource with a trailing slash, and a nameless client', function (): void {
        $client = oauthRegister();

        expect(oauth()->authorizeForm(array_diff_key(oauthQuery($client), ['state' => 1]))['_http'])->toBe(200)
            ->and(oauth()->authorizeForm(oauthQuery($client, ['resource' => OAUTH_BASE.'/mcp/']))['_http'])->toBe(200)
            ->and(oauth()->authorizeForm(oauthQuery($client))['_view']['client_name'])->toBeNull();
    });

    it('answers without redirecting when the client or redirect_uri cannot be trusted', function (): void {
        $client = oauthRegister();

        expect(oauth()->authorizeForm([]))->toBe(['_http' => 400, 'error' => 'invalid_client'])
            ->and(oauth()->authorizeForm(['client_id' => 'unknown']))->toBe(['_http' => 400, 'error' => 'invalid_client'])
            ->and(oauth()->authorizeForm(['client_id' => $client]))->toBe(['_http' => 400, 'error' => 'invalid_redirect_uri'])
            ->and(oauth()->authorizeForm(oauthQuery($client, ['redirect_uri' => OAUTH_REDIRECT_2])))->toBe(['_http' => 400, 'error' => 'invalid_redirect_uri']);
    });

    it('redirects other errors back to the client with state and iss', function (array $overrides, string $error): void {
        $result = oauth()->authorizeForm(oauthQuery(oauthRegister(), $overrides));

        expect($result['_http'])->toBe(302)
            ->and(oauthRedirectQuery($result))->toBe(['error' => $error, 'state' => 'st1', 'iss' => OAUTH_BASE]);
    })->with([
        'token response type' => [['response_type' => 'token'], 'unsupported_response_type'],
        'plain method' => [['code_challenge_method' => 'plain'], 'invalid_request'],
        'short challenge' => [['code_challenge' => 'short'], 'invalid_request'],
        'bad charset' => [['code_challenge' => str_repeat('!', 43)], 'invalid_request'],
        'other resource' => [['resource' => 'https://other.example/mcp'], 'invalid_target'],
    ]);

    it('appends error parameters with & to a redirect_uri that has a query', function (): void {
        $client = oauthRegister(OAUTH_REDIRECT_Q);
        $result = oauth()->authorizeForm(oauthQuery($client, ['redirect_uri' => OAUTH_REDIRECT_Q, 'response_type' => 'token']));

        expect($result['_location'])->toStartWith(OAUTH_REDIRECT_Q.'&error=');
    });
});

describe('authorize submit', function (): void {
    it('refuses a cross-origin submission and accepts the configured origin', function (): void {
        $requestId = oauthRequestId(oauthRegister());

        expect(oauth()->authorizeSubmit(['request_id' => $requestId, 'passphrase' => OAUTH_PASSPHRASE, 'decision' => 'approve'], 'https://evil.example'))
            ->toBe(['_http' => 403, 'error' => 'origin_not_allowed'])
            ->and(oauth()->authorizeSubmit(['request_id' => $requestId, 'passphrase' => OAUTH_PASSPHRASE, 'decision' => 'approve'], OAUTH_BASE)['_http'])
            ->toBe(302);
    });

    it('refuses an unknown request id', function (): void {
        expect(oauthSubmit('nope'))->toBe(['_http' => 400, 'error' => 'invalid_request']);
    });

    it('redirects a denial with access_denied and consumes the request', function (): void {
        $requestId = oauthRequestId(oauthRegister());
        $result = oauthSubmit($requestId, '', 'deny');

        expect(oauthRedirectQuery($result))->toBe(['error' => 'access_denied', 'state' => 'st1', 'iss' => OAUTH_BASE])
            ->and(oauthSubmit($requestId))->toBe(['_http' => 400, 'error' => 'invalid_request']);
    });

    it('re-renders the form after a wrong passphrase and keeps the request usable', function (): void {
        $requestId = oauthRequestId(oauthRegister());
        $wrong = oauthSubmit($requestId, 'wrong-passphrase');

        expect($wrong['_http'])->toBe(200)
            ->and($wrong['_view']['request_id'])->toBe($requestId)
            ->and($wrong['_view']['error'])->toBe(OAuthServer::WRONG_PASSPHRASE)
            ->and(oauthSubmit($requestId)['_http'])->toBe(302);
    });

    it('refuses an expired request', function (): void {
        $requestId = oauthRequestId(oauthRegister());
        $this->travel(601)->seconds();

        expect(oauthSubmit($requestId))->toBe(['_http' => 400, 'error' => 'invalid_request']);
    });

    it('issues a code once on approval', function (): void {
        $requestId = oauthRequestId(oauthRegister());
        $result = oauthSubmit($requestId);
        $query = oauthRedirectQuery($result);

        expect($result['_http'])->toBe(302)
            ->and($query['code'])->toBeString()->not->toBe('')
            ->and($query['state'])->toBe('st1')
            ->and($query['iss'])->toBe(OAUTH_BASE)
            ->and(oauthSubmit($requestId))->toBe(['_http' => 400, 'error' => 'invalid_request']);
    });

    it('grants dibs:write only when write is enabled and the box is ticked', function (): void {
        $client = oauthRegister();
        $scopeFor = fn (array $extra): string => oauthExchange(oauthCode($client, $extra), $client)['scope'];

        expect($scopeFor(['grant_write' => '1']))->toBe('dibs:read');
        config(['dibs-mcp.write_enabled' => true]);
        expect(oauth()->authorizeForm(oauthQuery($client))['_view']['write_offered'])->toBeTrue()
            ->and($scopeFor([]))->toBe('dibs:read')
            ->and($scopeFor(['grant_write' => 'on']))->toBe('dibs:read')
            ->and($scopeFor(['grant_write' => '1']))->toBe('dibs:read dibs:write');
    });
});

describe('passphrase lockout', function (): void {
    it('locks every request for 900 seconds after 5 failures, without checking the passphrase', function (): void {
        $client = oauthRegister();
        $requestId = oauthRequestId($client);
        foreach (range(0, 4) as $i) {
            if ($i === 3) {
                $requestId = oauthRequestId($client);
            }
            expect(oauthSubmit($requestId, 'wrong-'.$i)['_view']['error'])->toBe(OAuthServer::WRONG_PASSPHRASE);
        }

        expect(oauthSubmit($requestId))->toBe(['_http' => 429, 'error' => 'temporarily_unavailable'])
            ->and(oauthSubmit(oauthRequestId($client), '', 'deny'))->toBe(['_http' => 429, 'error' => 'temporarily_unavailable']);
        $this->travel(901)->seconds();
        expect(oauthSubmit(oauthRequestId($client))['_http'])->toBe(302);
    });

    it('allows 3 failed attempts per request, then consumes it', function (): void {
        $client = oauthRegister();
        $requestId = oauthRequestId($client);
        foreach (range(1, 3) as $i) {
            expect(oauthSubmit($requestId, 'bad-'.$i)['_view']['error'])->toBe(OAuthServer::WRONG_PASSPHRASE);
        }

        expect(oauthSubmit($requestId))->toBe(['_http' => 400, 'error' => 'invalid_request'])
            ->and(oauthSubmit(oauthRequestId($client))['_http'])->toBe(302);
    });

    it('counts a non-approve decision as a failure and does not count a success', function (): void {
        $client = oauthRegister();
        foreach (range(1, 4) as $_) {
            expect(oauthSubmit(oauthRequestId($client))['_http'])->toBe(302);
        }
        foreach (range(1, 4) as $_) {
            expect(oauthSubmit(oauthRequestId($client), OAUTH_PASSPHRASE, 'maybe')['_view']['error'])->toBe(OAuthServer::WRONG_PASSPHRASE);
        }

        expect(oauthSubmit(oauthRequestId($client))['_http'])->toBe(302);
    });
});

describe('token endpoint', function (): void {
    it('requires a form body and a supported grant type', function (array $post, ?string $type, string $error): void {
        $result = oauth()->token($post, $type);

        expect($result['_http'])->toBe(400)
            ->and($result['error'])->toBe($error)
            ->and($result['_headers'])->toBe(['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
    })->with([
        'json body' => [['grant_type' => 'authorization_code'], 'application/json', 'invalid_request'],
        'no content type' => [['grant_type' => 'authorization_code'], null, 'invalid_request'],
        'no grant_type' => [[], 'application/x-www-form-urlencoded', 'invalid_request'],
        'client_credentials' => [['grant_type' => 'client_credentials'], 'application/x-www-form-urlencoded', 'unsupported_grant_type'],
    ]);

    it('exchanges a code for tokens with a matching PKCE S256 verifier', function (): void {
        $client = oauthRegister();
        $tokens = oauthExchange(oauthCode($client), $client);

        expect($tokens['_http'])->toBe(200)
            ->and($tokens['access_token'])->toBeString()->not->toBe('')
            ->and($tokens['refresh_token'])->toBeString()->not->toBe('')
            ->and($tokens['token_type'])->toBe('Bearer')
            ->and($tokens['expires_in'])->toBe(300)
            ->and($tokens['scope'])->toBe('dibs:read')
            ->and($tokens['_headers'])->toBe(['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
    });

    it('refuses a code exchange that does not match', function (Closure $overrides, int $status, string $error): void {
        $client = oauthRegister();
        $other = oauthRegister();
        $result = oauthExchange(oauthCode($client), $client, $overrides($other));

        expect([$result['_http'], $result['error']])->toBe([$status, $error]);
    })->with([
        'unknown client' => [fn (): array => ['client_id' => 'unknown-client'], 401, 'invalid_client'],
        'other redirect_uri' => [fn (): array => ['redirect_uri' => OAUTH_REDIRECT_2], 400, 'invalid_grant'],
        'wrong verifier' => [fn (): array => ['code_verifier' => 'a-different-verifier-that-does-not-match-xxxxx'], 400, 'invalid_grant'],
        'short verifier' => [fn (): array => ['code_verifier' => 'too-short'], 400, 'invalid_request'],
        'code of another client' => [fn (string $other): array => ['client_id' => $other], 400, 'invalid_grant'],
        'other resource' => [fn (): array => ['resource' => 'https://other.example/mcp'], 400, 'invalid_target'],
        'non-string resource' => [fn (): array => ['resource' => ['x']], 400, 'invalid_target'],
        'missing verifier' => [fn (): array => ['code_verifier' => null], 400, 'invalid_request'],
    ]);

    it('accepts the resource with or without a trailing slash at the token endpoint', function (string $resource): void {
        $client = oauthRegister();

        expect(oauthExchange(oauthCode($client), $client, ['resource' => $resource])['_http'])->toBe(200);
    })->with([OAUTH_BASE.'/mcp', OAUTH_BASE.'/mcp/']);

    it('refuses an expired code', function (): void {
        $client = oauthRegister();
        $code = oauthCode($client);
        $this->travel(61)->seconds();

        expect(oauthExchange($code, $client)['error'])->toBe('invalid_grant');
    });

    it('revokes every token issued from a code when the code is replayed', function (): void {
        $client = oauthRegister();
        $code = oauthCode($client);
        $tokens = oauthExchange($code, $client);

        expect(oauthExchange($code, $client)['error'])->toBe('invalid_grant')
            ->and(oauth()->authenticate('Bearer '.$tokens['access_token']))->toBeNull()
            ->and(oauthRefresh($tokens['refresh_token'], $client)['error'])->toBe('invalid_grant');
    });

    it('rotates refresh tokens and revokes the family when a rotated one is replayed', function (): void {
        $client = oauthRegister();
        $first = oauthExchange(oauthCode($client), $client);
        $second = oauthRefresh($first['refresh_token'], $client);

        expect($second['_http'])->toBe(200)
            ->and($second['access_token'])->not->toBe($first['access_token'])
            ->and($second['refresh_token'])->not->toBe($first['refresh_token'])
            ->and($second['scope'])->toBe('dibs:read')
            ->and(oauth()->authenticate('Bearer '.$first['access_token']))->not->toBeNull()
            ->and(oauth()->authenticate('Bearer '.$second['access_token']))->not->toBeNull();

        expect(oauthRefresh($first['refresh_token'], $client)['error'])->toBe('invalid_grant')
            ->and(oauth()->authenticate('Bearer '.$first['access_token']))->toBeNull()
            ->and(oauth()->authenticate('Bearer '.$second['access_token']))->toBeNull()
            ->and(oauthRefresh($second['refresh_token'], $client)['error'])->toBe('invalid_grant');
    });

    it('keeps the granted scope through refresh', function (): void {
        config(['dibs-mcp.write_enabled' => true]);
        $client = oauthRegister();
        $tokens = oauthExchange(oauthCode($client, ['grant_write' => '1']), $client);

        expect(oauthRefresh($tokens['refresh_token'], $client)['scope'])->toBe('dibs:read dibs:write');
    });

    it('refuses an unknown, foreign or expired refresh token', function (): void {
        $client = oauthRegister();
        $other = oauthRegister();
        $tokens = oauthExchange(oauthCode($client), $client);

        expect(oauthRefresh('unknown-refresh-token', $client)['error'])->toBe('invalid_grant')
            ->and(oauthRefresh($tokens['refresh_token'], $other)['error'])->toBe('invalid_grant');
        $this->travel(3601)->seconds();
        expect(oauthRefresh($tokens['refresh_token'], $client)['error'])->toBe('invalid_grant');
    });
});

describe('bearer authentication', function (): void {
    it('accepts only a live access token in a Bearer header', function (): void {
        $client = oauthRegister();
        $tokens = oauthExchange(oauthCode($client), $client);
        $access = $tokens['access_token'];
        $expected = ['client_id' => $client, 'scope' => 'dibs:read'];

        expect(oauth()->authenticate('Bearer '.$access))->toBe($expected)
            ->and(oauth()->authenticate('bearer '.$access))->toBe($expected)
            ->and(oauth()->authenticate('Bearer not-a-token'))->toBeNull()
            ->and(oauth()->authenticate('Basic '.$access))->toBeNull()
            ->and(oauth()->authenticate($access))->toBeNull()
            ->and(oauth()->authenticate(''))->toBeNull()
            ->and(oauth()->authenticate(null))->toBeNull()
            ->and(oauth()->authenticate('Bearer '.$tokens['refresh_token']))->toBeNull();
        $this->travel(301)->seconds();
        expect(oauth()->authenticate('Bearer '.$access))->toBeNull();
    });
});

it('stores only hashes, in a 0600 file inside a 0700 directory', function (): void {
    $client = oauthRegister();
    $requestId = oauthRequestId($client);
    $code = oauthRedirectQuery(oauthSubmit($requestId))['code'];
    $tokens = oauthExchange($code, $client);

    $path = OAuthStore::path();
    expect(fileperms($path) & 0777)->toBe(0600)
        ->and(fileperms($this->stateDir) & 0777)->toBe(0700);

    $pdo = new PDO('sqlite:'.$path);
    $dump = '';
    foreach ($pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN) as $table) {
        foreach ($pdo->query('SELECT * FROM "'.$table.'"')->fetchAll(PDO::FETCH_NUM) as $row) {
            $dump .= implode('|', array_map(strval(...), $row))."\n";
        }
    }

    foreach ([$code, $tokens['access_token'], $tokens['refresh_token'], $requestId, OAUTH_PASSPHRASE] as $plain) {
        expect($dump)->not->toContain($plain);
    }
    foreach ([$code, $tokens['access_token'], $tokens['refresh_token'], $requestId] as $plain) {
        expect($dump)->toContain(hash('sha256', $plain));
    }
});

describe('rate limits', function (): void {
    it('counts /mcp requests in a rolling 60 seconds', function (): void {
        config(['dibs-mcp.rate_limit' => 2]);
        $store = app(OAuthStore::class);
        $now = (float) now()->getTimestamp();

        expect($store->reserveRequest($now))->toBeTrue()
            ->and($store->reserveRequest($now))->toBeTrue()
            ->and($store->reserveRequest($now))->toBeFalse()
            ->and($store->reserveRequest($now + 61))->toBeTrue();
    });

    it('counts write calls in a rolling 10 minutes', function (): void {
        config(['dibs-mcp.write_rate_limit' => 1]);
        $store = app(OAuthStore::class);
        $now = now()->getTimestamp();

        expect($store->reserveWrite($now))->toBeTrue()
            ->and($store->reserveWrite($now + 599))->toBeFalse()
            ->and($store->reserveWrite($now + OAuthStore::WRITE_RATE_WINDOW))->toBeTrue();
    });
});
