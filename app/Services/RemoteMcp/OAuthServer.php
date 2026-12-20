<?php

declare(strict_types=1);

namespace App\Services\RemoteMcp;

use Illuminate\Support\Facades\Date;
use JsonException;

/**
 * The OAuth 2.1 authorization-code flow (PKCE S256 only, public clients, passphrase approval) in front
 * of the remote MCP endpoint. Ported from Sessioneer's OAuthServer.
 *
 * Every method returns a plain result array the controller turns into a response: `_http` is the
 * status, `_headers` extra headers, `_location` a redirect target, `_view` the approval form's data,
 * and every other key is the JSON body. While the connector is disabled every method answers 404.
 */
final readonly class OAuthServer
{
    public const string WRONG_PASSPHRASE = 'Wrong passphrase';

    private const int AUTH_REQUEST_TTL = 600;

    private const int CODE_TTL = 60;

    private const int REGISTER_BODY_LIMIT = 8192;

    public function __construct(private OAuthStore $store) {}

    // -- metadata ---------------------------------------------------------------------------

    /** @return array<string, mixed> */
    public function protectedResourceMetadata(): array
    {
        if (! RemoteMcpConfig::enabled()) {
            return $this->notFound();
        }

        return [
            '_http' => 200,
            'resource' => RemoteMcpConfig::resource(),
            'authorization_servers' => [RemoteMcpConfig::baseUrl()],
            'scopes_supported' => RemoteMcpConfig::scopesSupported(),
            'bearer_methods_supported' => ['header'],
        ];
    }

    /** @return array<string, mixed> */
    public function authorizationServerMetadata(): array
    {
        if (! RemoteMcpConfig::enabled()) {
            return $this->notFound();
        }
        $base = RemoteMcpConfig::baseUrl();

        return [
            '_http' => 200,
            'issuer' => $base,
            'authorization_endpoint' => $base.'/oauth/authorize',
            'token_endpoint' => $base.'/oauth/token',
            'registration_endpoint' => $base.'/oauth/register',
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'scopes_supported' => RemoteMcpConfig::scopesSupported(),
        ];
    }

    // -- registration (RFC 7591) -----------------------------------------------------------

    /** @return array<string, mixed> */
    public function register(string $rawJson, ?string $contentType): array
    {
        if (! RemoteMcpConfig::enabled()) {
            return $this->notFound();
        }
        if ($this->mediaType($contentType) !== 'application/json') {
            return ['_http' => 415, 'error' => 'unsupported_media_type'];
        }
        if (strlen($rawJson) > self::REGISTER_BODY_LIMIT) {
            return ['_http' => 413, 'error' => 'input_too_large'];
        }
        try {
            $body = json_decode($rawJson, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $this->invalidMetadata();
        }
        if (! is_array($body) || ($body !== [] && array_is_list($body))) {
            return $this->invalidMetadata();
        }

        $redirectUris = $body['redirect_uris'] ?? null;
        if (! is_array($redirectUris) || $redirectUris === [] || ! array_is_list($redirectUris)) {
            return ['_http' => 400, 'error' => 'invalid_redirect_uri'];
        }
        foreach ($redirectUris as $uri) {
            if (! is_string($uri) || ! in_array($uri, RemoteMcpConfig::allowedRedirectUris(), true)) {
                return ['_http' => 400, 'error' => 'invalid_redirect_uri'];
            }
        }
        /** @var list<string> $redirectUris */
        $clientName = null;
        if (array_key_exists('client_name', $body)) {
            $name = $body['client_name'];
            if (! is_string($name) || mb_strlen($name) > 200) {
                return $this->invalidMetadata();
            }
            $clientName = trim($name);
        }
        if (array_key_exists('token_endpoint_auth_method', $body) && $body['token_endpoint_auth_method'] !== 'none') {
            return $this->invalidMetadata();
        }
        if (array_key_exists('grant_types', $body) && ! $this->isSubsetList($body['grant_types'], ['authorization_code', 'refresh_token'])) {
            return $this->invalidMetadata();
        }
        if (array_key_exists('response_types', $body) && ! $this->isSubsetList($body['response_types'], ['code'])) {
            return $this->invalidMetadata();
        }

        $now = $this->now();
        $clientId = $this->b64url(random_bytes(16));
        if ($this->store->registerClient($clientId, $now, $redirectUris, $clientName) !== null) {
            return ['_http' => 429, 'error' => 'temporarily_unavailable'];
        }

        $response = ['_http' => 201, 'client_id' => $clientId, 'client_id_issued_at' => $now];
        if ($clientName !== null) {
            $response['client_name'] = $clientName;
        }

        return $response + [
            'redirect_uris' => $redirectUris,
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
        ];
    }

    // -- authorization ---------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function authorizeForm(array $query): array
    {
        if (! RemoteMcpConfig::enabled()) {
            return $this->notFound();
        }

        $clientId = $query['client_id'] ?? null;
        $client = is_string($clientId) ? $this->store->client($clientId) : null;
        if (! is_string($clientId) || $client === null) {
            return ['_http' => 400, 'error' => 'invalid_client'];
        }

        $redirectUri = $query['redirect_uri'] ?? null;
        if (! is_string($redirectUri) || ! in_array($redirectUri, $client['redirect_uris'], true)) {
            return ['_http' => 400, 'error' => 'invalid_redirect_uri'];
        }

        $state = is_string($query['state'] ?? null) ? $query['state'] : null;
        $fail = static fn (string $error): array => self::redirect($redirectUri, ['error' => $error, 'state' => $state, 'iss' => RemoteMcpConfig::baseUrl()]);

        if (($query['response_type'] ?? null) !== 'code') {
            return $fail('unsupported_response_type');
        }
        if (($query['code_challenge_method'] ?? null) !== 'S256') {
            return $fail('invalid_request');
        }
        $challenge = $query['code_challenge'] ?? null;
        if (! is_string($challenge) || preg_match('/^[A-Za-z0-9_-]{43}$/D', $challenge) !== 1) {
            return $fail('invalid_request');
        }
        $resource = null;
        if (array_key_exists('resource', $query)) {
            $given = $query['resource'];
            if (! is_string($given) || rtrim($given, '/') !== RemoteMcpConfig::resource()) {
                return $fail('invalid_target');
            }
            $resource = $given;
        }

        $requestId = $this->b64url(random_bytes(16));
        $now = $this->now();
        $stored = $this->store->createAuthRequest([
            'request_id_hash' => hash('sha256', $requestId),
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'code_challenge' => $challenge,
            'state' => $state,
            'resource' => $resource,
            'expires_at' => $now + self::AUTH_REQUEST_TTL,
        ], $now);
        if (! $stored) {
            return ['_http' => 429, 'error' => 'temporarily_unavailable'];
        }

        return $this->form($requestId, $client['client_name'], $redirectUri, null);
    }

    /**
     * @param  array<string, mixed>  $post
     * @return array<string, mixed>
     */
    public function authorizeSubmit(array $post, ?string $origin): array
    {
        if (! RemoteMcpConfig::enabled()) {
            return $this->notFound();
        }
        if ($origin !== null && $origin !== RemoteMcpConfig::baseOrigin()) {
            return ['_http' => 403, 'error' => 'origin_not_allowed'];
        }

        $requestId = $post['request_id'] ?? null;
        if (! is_string($requestId) || $requestId === '') {
            return $this->invalidRequest();
        }
        $requestHash = hash('sha256', $requestId);
        $now = $this->now();
        $request = $this->store->findAuthRequest($requestHash);
        if ($request === null || $request['used'] !== 0 || $request['expires_at'] <= $now) {
            return $this->invalidRequest();
        }
        if ($this->store->recentFailures($now) >= OAuthStore::MAX_LOCKOUT_FAILURES) {
            return $this->locked();
        }

        $issuer = RemoteMcpConfig::baseUrl();
        if (($post['decision'] ?? null) === 'deny') {
            $this->store->consumeAuthRequest($requestHash);

            return self::redirect($request['redirect_uri'], ['error' => 'access_denied', 'state' => $request['state'], 'iss' => $issuer]);
        }

        $reservation = $this->store->reserveAttempt($requestHash, $now);
        if ($reservation['status'] === 'locked') {
            return $this->locked();
        }
        if ($reservation['status'] !== 'ok') {
            return $this->invalidRequest();
        }

        $passphrase = $post['passphrase'] ?? null;
        $hash = RemoteMcpConfig::passphraseHash();
        $ok = is_string($passphrase) && $hash !== '' && password_verify($passphrase, $hash);

        if (($post['decision'] ?? null) !== 'approve' || ! $ok) {
            if (($reservation['attempts'] ?? 0) >= OAuthStore::MAX_ATTEMPTS_PER_REQUEST) {
                $this->store->consumeAuthRequest($requestHash);
            }
            $client = $this->store->client($request['client_id']);

            return $this->form($requestId, $client['client_name'] ?? null, $request['redirect_uri'], self::WRONG_PASSPHRASE);
        }

        $this->store->releaseAttempt($reservation['failure_id'] ?? 0);
        $code = $this->b64url(random_bytes(32));
        // Write is granted only by the checkbox's exact value while the gate is on at this moment.
        $scope = RemoteMcpConfig::writeEnabled() && ($post['grant_write'] ?? null) === '1'
            ? RemoteMcpConfig::SCOPE_READ.' '.RemoteMcpConfig::SCOPE_WRITE
            : RemoteMcpConfig::SCOPE_READ;
        $this->store->issueCode(hash('sha256', $code), $request['client_id'], $request['redirect_uri'], $request['code_challenge'], $now + self::CODE_TTL, $scope);
        $this->store->consumeAuthRequest($requestHash);

        return self::redirect($request['redirect_uri'], ['code' => $code, 'state' => $request['state'], 'iss' => $issuer]);
    }

    // -- token endpoint (RFC 6749 §5) ------------------------------------------------------

    /**
     * @param  array<string, mixed>  $post
     * @return array<string, mixed>
     */
    public function token(array $post, ?string $contentType): array
    {
        if (! RemoteMcpConfig::enabled()) {
            return $this->notFound();
        }
        $result = match (true) {
            $this->mediaType($contentType) !== 'application/x-www-form-urlencoded' => $this->invalidRequest(),
            ! is_string($post['grant_type'] ?? null) || $post['grant_type'] === '' => $this->invalidRequest(),
            $post['grant_type'] === 'authorization_code' => $this->tokenFromCode($post),
            $post['grant_type'] === 'refresh_token' => $this->tokenFromRefresh($post),
            default => ['_http' => 400, 'error' => 'unsupported_grant_type'],
        };
        $result['_headers'] = ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache'];

        return $result;
    }

    /**
     * @param  array<string, mixed>  $post
     * @return array<string, mixed>
     */
    private function tokenFromCode(array $post): array
    {
        $code = $post['code'] ?? null;
        $redirectUri = $post['redirect_uri'] ?? null;
        $clientId = $post['client_id'] ?? null;
        $verifier = $post['code_verifier'] ?? null;
        if (! is_string($code) || ! is_string($redirectUri) || ! is_string($clientId) || ! is_string($verifier)) {
            return $this->invalidRequest();
        }
        if ($this->store->client($clientId) === null) {
            return ['_http' => 401, 'error' => 'invalid_client'];
        }
        if (array_key_exists('resource', $post) && (! is_string($post['resource']) || rtrim($post['resource'], '/') !== RemoteMcpConfig::resource())) {
            return ['_http' => 400, 'error' => 'invalid_target'];
        }
        if (preg_match('/^[A-Za-z0-9._~-]{43,128}$/D', $verifier) !== 1) {
            return $this->invalidRequest();
        }
        $challenge = $this->b64url(hash('sha256', $verifier, true));

        return $this->tokenResult($this->store->exchangeCode(hash('sha256', $code), $clientId, $redirectUri, $challenge, $this->now()));
    }

    /**
     * @param  array<string, mixed>  $post
     * @return array<string, mixed>
     */
    private function tokenFromRefresh(array $post): array
    {
        $refreshToken = $post['refresh_token'] ?? null;
        $clientId = $post['client_id'] ?? null;
        if (! is_string($refreshToken) || ! is_string($clientId)) {
            return $this->invalidRequest();
        }

        return $this->tokenResult($this->store->rotateRefresh(hash('sha256', $refreshToken), $clientId, $this->now()));
    }

    /**
     * @param  array{ok: bool, access_token?: string, refresh_token?: string, scope?: string, error?: string}  $result
     * @return array<string, mixed>
     */
    private function tokenResult(array $result): array
    {
        if ($result['ok'] !== true) {
            return ['_http' => 400, 'error' => $result['error'] ?? 'invalid_grant'];
        }

        return [
            '_http' => 200,
            'access_token' => $result['access_token'] ?? '',
            'token_type' => 'Bearer',
            'expires_in' => RemoteMcpConfig::accessTtl(),
            'refresh_token' => $result['refresh_token'] ?? '',
            'scope' => $result['scope'] ?? RemoteMcpConfig::SCOPE_READ,
        ];
    }

    // -- bearer authentication -------------------------------------------------------------

    /** @return array{client_id: string, scope: string}|null */
    public function authenticate(?string $authorizationHeader): ?array
    {
        if (! RemoteMcpConfig::enabled()) {
            return null;
        }
        if (! is_string($authorizationHeader) || preg_match('/^Bearer (\S+)$/iD', $authorizationHeader, $match) !== 1) {
            return null;
        }

        return $this->store->authenticateToken(hash('sha256', $match[1]), $this->now());
    }

    // -- helpers ----------------------------------------------------------------------------

    private function now(): int
    {
        return Date::now()->getTimestamp();
    }

    private function b64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private function mediaType(?string $contentType): string
    {
        return strtolower(trim(explode(';', (string) $contentType)[0]));
    }

    /** @param list<string> $allowed */
    private function isSubsetList(mixed $value, array $allowed): bool
    {
        if (! is_array($value) || ! array_is_list($value)) {
            return false;
        }

        return array_all($value, fn (mixed $item): bool => is_string($item) && in_array($item, $allowed, true));
    }

    /** @return array<string, mixed> */
    private function form(string $requestId, ?string $clientName, string $redirectUri, ?string $error): array
    {
        return [
            '_http' => 200,
            '_headers' => [
                'X-Frame-Options' => 'DENY',
                'Content-Security-Policy' => "default-src 'none'; frame-ancestors 'none'; style-src 'unsafe-inline'",
            ],
            '_view' => [
                'request_id' => $requestId,
                'client_name' => $clientName,
                'redirect_host' => (string) (parse_url($redirectUri, PHP_URL_HOST) ?? ''),
                'write_offered' => RemoteMcpConfig::writeEnabled(),
                'error' => $error,
            ],
        ];
    }

    /**
     * @param  array<string, ?string>  $params
     * @return array<string, mixed>
     */
    private static function redirect(string $redirectUri, array $params): array
    {
        $parts = [];
        foreach ($params as $key => $value) {
            if ($value !== null) {
                $parts[] = $key.'='.rawurlencode($value);
            }
        }

        return ['_http' => 302, '_location' => $redirectUri.(str_contains($redirectUri, '?') ? '&' : '?').implode('&', $parts)];
    }

    /** @return array<string, mixed> */
    private function notFound(): array
    {
        return ['_http' => 404, 'error' => 'not_found'];
    }

    /** @return array<string, mixed> */
    private function invalidRequest(): array
    {
        return ['_http' => 400, 'error' => 'invalid_request'];
    }

    /** @return array<string, mixed> */
    private function invalidMetadata(): array
    {
        return ['_http' => 400, 'error' => 'invalid_client_metadata'];
    }

    /** @return array<string, mixed> */
    private function locked(): array
    {
        return ['_http' => 429, 'error' => 'temporarily_unavailable'];
    }
}
