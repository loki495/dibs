<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;

/*
 * The OAuth endpoints over HTTP: routed without session or CSRF middleware, 404 while disabled,
 * JSON with no-store headers, the approval form as HTML, and a full register → authorize → token
 * round trip. OAuthServerTest covers the flow's rules in detail.
 */

beforeEach(function (): void {
    $this->stateDir = sys_get_temp_dir().'/dibs-test-mcp-http-'.getmypid().'-'.bin2hex(random_bytes(4));
    config([
        'dibs-mcp.enabled' => true,
        'dibs-mcp.write_enabled' => false,
        'dibs-mcp.public_base_url' => 'https://dibs.example',
        'dibs-mcp.passphrase_hash' => password_hash('route-passphrase', PASSWORD_BCRYPT, ['cost' => 4]),
        'dibs-mcp.allowed_redirect_uris' => 'https://client.example/callback',
        'dibs-mcp.state_dir' => $this->stateDir,
    ]);
});

afterEach(function (): void {
    File::deleteDirectory($this->stateDir);
});

it('answers 404 on every OAuth path while disabled', function (string $method, string $uri): void {
    config(['dibs-mcp.enabled' => false]);

    $this->call($method, $uri)->assertNotFound()->assertExactJson(['error' => 'not_found']);
})->with([
    ['GET', '/.well-known/oauth-protected-resource'],
    ['GET', '/.well-known/oauth-protected-resource/mcp'],
    ['GET', '/.well-known/oauth-authorization-server'],
    ['POST', '/oauth/register'],
    ['GET', '/oauth/authorize'],
    ['POST', '/oauth/authorize'],
    ['POST', '/oauth/token'],
]);

it('serves metadata as uncached JSON without a session cookie', function (): void {
    $response = $this->get('/.well-known/oauth-authorization-server');

    $response->assertOk()
        ->assertJsonPath('issuer', 'https://dibs.example')
        ->assertJsonPath('token_endpoint', 'https://dibs.example/oauth/token')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertCookieMissing(config('session.cookie'));
    expect($response->headers->get('Cache-Control'))->toContain('no-store');
    $this->get('/.well-known/oauth-protected-resource/mcp')->assertOk()->assertJsonPath('resource', 'https://dibs.example/mcp');
});

it('completes register, authorize and token over HTTP without a CSRF token', function (): void {
    $client = $this->postJson('/oauth/register', ['redirect_uris' => ['https://client.example/callback'], 'client_name' => 'Claude'])
        ->assertCreated()
        ->json('client_id');

    $verifier = str_repeat('v', 64);
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    $form = $this->get('/oauth/authorize?'.http_build_query([
        'client_id' => $client,
        'redirect_uri' => 'https://client.example/callback',
        'response_type' => 'code',
        'code_challenge_method' => 'S256',
        'code_challenge' => $challenge,
        'state' => 'abc',
    ]));
    $form->assertOk()
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertSee('Claude (hosted at client.example)', false)
        ->assertDontSee('grant_write');
    preg_match('/name="request_id" value="([^"]+)"/', (string) $form->getContent(), $match);

    $wrong = $this->post('/oauth/authorize', ['request_id' => $match[1], 'passphrase' => 'nope', 'decision' => 'approve']);
    $wrong->assertOk()->assertSee('Wrong passphrase');

    $approved = $this->post('/oauth/authorize', ['request_id' => $match[1], 'passphrase' => 'route-passphrase', 'decision' => 'approve'], ['Origin' => 'https://dibs.example']);
    $approved->assertRedirect();
    parse_str((string) parse_url((string) $approved->headers->get('Location'), PHP_URL_QUERY), $query);
    expect($query['state'])->toBe('abc')->and($query['iss'])->toBe('https://dibs.example');

    $this->post('/oauth/token', [
        'grant_type' => 'authorization_code',
        'code' => $query['code'],
        'redirect_uri' => 'https://client.example/callback',
        'client_id' => $client,
        'code_verifier' => $verifier,
    ])->assertOk()
        ->assertJsonPath('token_type', 'Bearer')
        ->assertJsonPath('scope', 'dibs:read')
        ->assertHeader('Pragma', 'no-cache');
});

it('refuses a cross-origin approval', function (): void {
    $this->post('/oauth/authorize', ['request_id' => 'x', 'decision' => 'approve'], ['Origin' => 'https://evil.example'])
        ->assertForbidden()
        ->assertExactJson(['error' => 'origin_not_allowed']);
});

it('shows the write grant checkbox only when write is enabled', function (): void {
    config(['dibs-mcp.write_enabled' => true]);
    $client = $this->postJson('/oauth/register', ['redirect_uris' => ['https://client.example/callback']])->json('client_id');

    $this->get('/oauth/authorize?'.http_build_query([
        'client_id' => $client,
        'redirect_uri' => 'https://client.example/callback',
        'response_type' => 'code',
        'code_challenge_method' => 'S256',
        'code_challenge' => str_repeat('a', 43),
    ]))->assertOk()->assertSee('name="grant_write" value="1"', false)->assertSee('An MCP client')
        ->assertSee('create tasks and knowledge records, comment, add plan steps, set task owners, create and change labels, close or reopen records, and release claims whose lease expired or whose holder is gone. Rule records stay read-only.');
});

it('passes the passphrase and state through untrimmed and keeps an empty state', function (string $state): void {
    config(['dibs-mcp.passphrase_hash' => password_hash(' spaced passphrase ', PASSWORD_BCRYPT, ['cost' => 4])]);
    $client = $this->postJson('/oauth/register', ['redirect_uris' => ['https://client.example/callback']])->json('client_id');
    $form = $this->get('/oauth/authorize?'.http_build_query([
        'client_id' => $client,
        'redirect_uri' => 'https://client.example/callback',
        'response_type' => 'code',
        'code_challenge_method' => 'S256',
        'code_challenge' => str_repeat('a', 43),
        'state' => $state,
    ]));
    $form->assertOk();
    expect($form->headers->get('Content-Security-Policy'))->toContain("frame-ancestors 'none'");
    preg_match('/name="request_id" value="([^"]+)"/', (string) $form->getContent(), $match);

    $approved = $this->post('/oauth/authorize', ['request_id' => $match[1], 'passphrase' => ' spaced passphrase ', 'decision' => 'approve']);

    $approved->assertRedirect();
    parse_str((string) parse_url((string) $approved->headers->get('Location'), PHP_URL_QUERY), $query);
    expect($query)->toHaveKey('state')->and($query['state'])->toBe($state);
})->with([
    'padded state' => [' st 1 '],
    'empty state' => [''],
]);

it('refuses a JSON body at the token endpoint', function (): void {
    $this->postJson('/oauth/token', ['grant_type' => 'authorization_code'])
        ->assertStatus(400)
        ->assertExactJson(['error' => 'invalid_request'])
        ->assertHeader('Pragma', 'no-cache');
});
