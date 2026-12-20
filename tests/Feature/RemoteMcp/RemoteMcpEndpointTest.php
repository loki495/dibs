<?php

declare(strict_types=1);

use App\Models\ChangeLog;
use App\Models\Issue;
use App\Models\McpCallLog;
use App\Services\RemoteMcp\OAuthServer;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;

/*
 * The remote MCP endpoint's transport gate (AuthenticateRemoteMcp) and the per-IP limits on the OAuth
 * routes (ThrottleRemoteMcpByIp), over HTTP: each refusal has its documented status, and a live
 * token reaches RemoteTodoServer.
 */

function remoteMcpToken(string $grantWrite = ''): string
{
    $server = app(OAuthServer::class);
    $client = $server->register((string) json_encode(['redirect_uris' => ['https://client.example/callback']]), 'application/json')['client_id'];
    $verifier = str_repeat('v', 64);
    $form = $server->authorizeForm([
        'client_id' => $client,
        'redirect_uri' => 'https://client.example/callback',
        'response_type' => 'code',
        'code_challenge_method' => 'S256',
        'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
    ]);
    $approved = $server->authorizeSubmit(['request_id' => $form['_view']['request_id'], 'passphrase' => 'endpoint-passphrase', 'decision' => 'approve', 'grant_write' => $grantWrite], null);
    parse_str((string) parse_url($approved['_location'], PHP_URL_QUERY), $query);

    return $server->token([
        'grant_type' => 'authorization_code',
        'code' => $query['code'],
        'redirect_uri' => 'https://client.example/callback',
        'client_id' => $client,
        'code_verifier' => $verifier,
    ], 'application/x-www-form-urlencoded')['access_token'];
}

/** @param array<string, mixed> $message */
function remoteMcpPost(array $message, ?string $token, array $headers = []): TestResponse
{
    $headers = array_merge(['Content-Type' => 'application/json', 'Accept' => 'application/json, text/event-stream'], $headers);
    if ($token !== null) {
        $headers['Authorization'] = 'Bearer '.$token;
    }

    return test()->call('POST', '/mcp', [], [], [], test()->transformHeadersToServerVars($headers), (string) json_encode($message));
}

/** @return list<string> */
function remoteMcpToolNames(string $token): array
{
    $names = [];
    $cursor = null;
    $seenCursors = [];
    do {
        $response = remoteMcpPost([
            'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list',
            'params' => $cursor === null ? new stdClass : ['cursor' => $cursor],
        ], $token)->assertOk()->assertJsonMissingPath('error')->assertJsonStructure(['result' => ['tools']]);
        array_push($names, ...collect($response->json('result.tools'))->pluck('name')->all());
        $cursor = $response->json('result.nextCursor');
        if ($cursor !== null) {
            expect($cursor)->toBeString()->not->toBeEmpty()->not->toBeIn($seenCursors);
            $seenCursors[] = $cursor;
        }
    } while ($cursor !== null);
    sort($names);

    return $names;
}

function remoteMcpInitialize(): array
{
    return ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new stdClass, 'clientInfo' => ['name' => 'claude-test', 'version' => '1']]];
}

beforeEach(function (): void {
    $this->stateDir = sys_get_temp_dir().'/dibs-test-mcp-endpoint-'.getmypid().'-'.bin2hex(random_bytes(4));
    config([
        'dibs-mcp.enabled' => true,
        'dibs-mcp.public_base_url' => 'https://dibs.example',
        'dibs-mcp.passphrase_hash' => password_hash('endpoint-passphrase', PASSWORD_BCRYPT, ['cost' => 4]),
        'dibs-mcp.allowed_redirect_uris' => 'https://client.example/callback',
        'dibs-mcp.state_dir' => $this->stateDir,
    ]);
});

afterEach(function (): void {
    File::deleteDirectory($this->stateDir);
});

describe('transport gate', function (): void {
    it('answers 404 on every verb while disabled', function (string $method): void {
        config(['dibs-mcp.enabled' => false]);

        $this->call($method, '/mcp')->assertNotFound()->assertExactJson(['error' => 'not_found']);
    })->with(['POST', 'GET', 'DELETE']);

    it('refuses any request carrying an Origin header, even with a live token', function (): void {
        remoteMcpPost(remoteMcpInitialize(), remoteMcpToken(), ['Origin' => 'https://dibs.example'])
            ->assertForbidden()
            ->assertExactJson(['error' => 'origin_not_allowed']);
    });

    it('challenges a request without a token with the resource metadata URL', function (): void {
        remoteMcpPost(remoteMcpInitialize(), null)
            ->assertUnauthorized()
            ->assertExactJson(['error' => 'invalid_token'])
            ->assertHeader('WWW-Authenticate', 'Bearer resource_metadata="https://dibs.example/.well-known/oauth-protected-resource"');
    });

    it('marks a rejected token as invalid_token in the challenge', function (string $token): void {
        remoteMcpPost(remoteMcpInitialize(), $token)
            ->assertUnauthorized()
            ->assertHeader('WWW-Authenticate', 'Bearer resource_metadata="https://dibs.example/.well-known/oauth-protected-resource", error="invalid_token"');
    })->with(['unknown token' => ['not-a-real-token']]);

    it('refuses an expired access token', function (): void {
        $token = remoteMcpToken();
        $this->travel(3601)->seconds();

        remoteMcpPost(remoteMcpInitialize(), $token)->assertUnauthorized();
    });

    it('refuses a non-JSON body', function (): void {
        $this->call('POST', '/mcp', [], [], [], $this->transformHeadersToServerVars([
            'Authorization' => 'Bearer '.remoteMcpToken(),
            'Content-Type' => 'text/plain',
        ]), 'hello')->assertStatus(415)->assertExactJson(['error' => 'unsupported_media_type']);
    });

    it('refuses a body over 64 KiB', function (): void {
        $message = remoteMcpInitialize();
        $message['params']['pad'] = str_repeat('a', 65536);

        remoteMcpPost($message, remoteMcpToken())->assertStatus(413)->assertExactJson(['error' => 'input_too_large']);
    });

    it('refuses requests over the global rate limit with Retry-After', function (): void {
        config(['dibs-mcp.rate_limit' => 2]);
        $token = remoteMcpToken();
        remoteMcpPost(remoteMcpInitialize(), $token)->assertOk();
        remoteMcpPost(remoteMcpInitialize(), $token)->assertOk();

        remoteMcpPost(remoteMcpInitialize(), $token)
            ->assertStatus(429)
            ->assertExactJson(['error' => 'rate_limited'])
            ->assertHeader('Retry-After', '60');
    });

    it('answers 405 to GET with a live token, since the server never streams', function (): void {
        $this->get('/mcp', ['Authorization' => 'Bearer '.remoteMcpToken()])->assertStatus(405)->assertHeader('Allow', 'POST');
    });
});

describe('a live token', function (): void {
    it('initializes the remote server without a session cookie', function (): void {
        $response = remoteMcpPost(remoteMcpInitialize(), remoteMcpToken());

        $response->assertOk()
            ->assertJsonPath('jsonrpc', '2.0')
            ->assertJsonPath('id', 1)
            ->assertJsonPath('result.serverInfo.name', 'Dibs')
            ->assertCookieMissing(config('session.cookie'));
    });

    it('lists and calls the remote tools', function (): void {
        $token = remoteMcpToken();

        $list = remoteMcpPost(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list', 'params' => new stdClass], $token);
        $list->assertOk();
        expect(collect($list->json('result.tools'))->pluck('name')->all())->toContain('todo_status')
            ->not->toContain('todo_claim');

        $call = remoteMcpPost(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => ['name' => 'todo_status', 'arguments' => new stdClass]], $token);
        $call->assertOk()->assertJsonPath('result.isError', false);
    });

    it('accepts a token whose client was granted write', function (): void {
        config(['dibs-mcp.write_enabled' => true]);

        remoteMcpPost(remoteMcpInitialize(), remoteMcpToken('1'))->assertOk();
    });

    it('hides and refuses the write tools for a read-only token', function (): void {
        config(['dibs-mcp.write_enabled' => true]);
        $token = remoteMcpToken();
        $issue = Issue::factory()->create();

        $names = collect(remoteMcpPost(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list', 'params' => new stdClass], $token)->json('result.tools'))->pluck('name');
        $call = remoteMcpPost(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => ['name' => 'todo_set_owner', 'arguments' => ['id' => $issue->id, 'owner' => 'Andres']]], $token);

        expect($names)->toHaveCount(11)->not->toContain('todo_comment')->not->toContain('todo_add_plan_step')->not->toContain('todo_set_owner', 'todo_create_label', 'todo_update_labels', 'todo_close', 'todo_reopen', 'todo_release_claim')
            ->and($call->json('error') ?? $call->json('result.isError'))->not->toBeNull()->not->toBeFalse()
            ->and($issue->refresh()->owner)->toBeNull();
    });

    it('hides the write tools from a write token once remote writes are disabled', function (): void {
        config(['dibs-mcp.write_enabled' => true]);
        $token = remoteMcpToken('1');
        config(['dibs-mcp.write_enabled' => false]);

        $names = collect(remoteMcpPost(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list', 'params' => new stdClass], $token)->json('result.tools'))->pluck('name');

        expect($names)->toHaveCount(11)->not->toContain('todo_set_owner', 'todo_create_label', 'todo_update_labels', 'todo_close', 'todo_reopen', 'todo_release_claim');
    });

    it('lists and runs the write tools for a write token, attributed to the remote client', function (): void {
        config(['dibs-mcp.write_enabled' => true]);
        $token = remoteMcpToken('1');
        $issue = Issue::factory()->create();

        $names = remoteMcpToolNames($token);
        remoteMcpPost(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => ['name' => 'todo_set_owner', 'arguments' => ['id' => $issue->id, 'owner' => 'Andres'], '_meta' => ['clientInfo' => ['name' => 'spoofed-local-agent']]]], $token)
            ->assertOk()->assertJsonPath('result.isError', false);

        expect($names)->toHaveCount(20)->toContain('todo_comment', 'todo_add_plan_step', 'todo_set_owner', 'todo_create', 'todo_create_label', 'todo_update_labels', 'todo_close', 'todo_reopen', 'todo_release_claim')
            ->and($names)->toBe([
                'todo_add_plan_step', 'todo_claim_status', 'todo_close', 'todo_comment', 'todo_context',
                'todo_create', 'todo_create_label', 'todo_dropped', 'todo_list', 'todo_metadata',
                'todo_next', 'todo_peek', 'todo_queue_status', 'todo_release_claim', 'todo_reopen', 'todo_search', 'todo_set_owner',
                'todo_show', 'todo_status', 'todo_update_labels',
            ])
            ->and($issue->refresh()->owner)->toBe('Andres')
            ->and(McpCallLog::query()->where('tool', 'todo_set_owner')->sole()->agent_label)->toStartWith('mcp-remote:')->toHaveLength(19)
            ->and(ChangeLog::query()->where('action', 'SetTodoOwner')->sole()->actor_label)->toStartWith('mcp-remote:');
    });
});

it('creates through the remote transport and audits the authenticated client', function (): void {
    config(['dibs-mcp.write_enabled' => true, 'github.owner' => '', 'github.repository' => '']);
    $token = remoteMcpToken('1');

    remoteMcpPost(['jsonrpc' => '2.0', 'id' => 4, 'method' => 'tools/call', 'params' => ['name' => 'todo_create', 'arguments' => ['title' => 'Audited remote create', 'body' => 'Remote detail'], '_meta' => ['clientInfo' => ['name' => 'spoofed-local-agent']]]], $token)
        ->assertOk()->assertJsonPath('result.isError', false);

    expect(Issue::query()->sole()->title)->toBe('Audited remote create')
        ->and(McpCallLog::query()->where('tool', 'todo_create')->sole()->agent_label)->toStartWith('mcp-remote:')->toHaveLength(19)
        ->and(ChangeLog::query()->where('action', 'CreateTodoIssue')->sole()->actor_label)->toStartWith('mcp-remote:');
});

describe('per-IP limits on the OAuth routes', function (): void {
    beforeEach(function (): void {
        config(['dibs.trusted_proxies' => ['127.0.0.1']]);
    });

    it('allows 5 registrations per IP per hour and counts each IP apart', function (): void {
        $register = fn (string $ip): TestResponse => $this->postJson('/oauth/register', ['redirect_uris' => ['https://client.example/callback']], ['CF-Connecting-IP' => $ip]);
        foreach (range(1, 5) as $_) {
            $register('203.0.113.7')->assertCreated();
        }

        $register('203.0.113.7')->assertStatus(429)->assertExactJson(['error' => 'rate_limited'])->assertHeader('Retry-After', '3600');
        $register('203.0.113.8')->assertCreated();
        $this->travel(3601)->seconds();
        $register('203.0.113.7')->assertCreated();
    });

    it('limits all OAuth requests from one IP per 10 minutes', function (): void {
        config(['dibs-mcp.oauth_ip_limit' => 3]);
        foreach (range(1, 3) as $_) {
            $this->get('/oauth/authorize', ['CF-Connecting-IP' => '198.51.100.1'])->assertStatus(400);
        }

        $this->get('/oauth/authorize', ['CF-Connecting-IP' => '198.51.100.1'])->assertStatus(429)->assertHeader('Retry-After', '600');
        $this->post('/oauth/token', [], ['CF-Connecting-IP' => '198.51.100.1'])->assertStatus(429);
        $this->get('/oauth/authorize', ['CF-Connecting-IP' => '198.51.100.2'])->assertStatus(400);
        $this->get('/.well-known/oauth-authorization-server', ['CF-Connecting-IP' => '198.51.100.1'])->assertOk();
    });

    it('falls back to the request IP when the header is missing, malformed or not configured', function (array $config, array $first, array $second): void {
        config(['dibs-mcp.oauth_ip_limit' => 1] + $config);
        $this->get('/oauth/authorize', $first)->assertStatus(400);

        $this->get('/oauth/authorize', $second)->assertStatus(429);
    })->with([
        'missing header' => [[], [], []],
        'malformed header' => [[], ['CF-Connecting-IP' => 'not-an-ip'], []],
        'header not configured' => [['dibs-mcp.client_ip_header' => ''], ['CF-Connecting-IP' => '192.0.2.1'], ['CF-Connecting-IP' => '192.0.2.2']],
        'peer not a trusted proxy' => [['dibs.trusted_proxies' => ['10.9.0.0/16']], ['CF-Connecting-IP' => '192.0.2.1'], ['CF-Connecting-IP' => '192.0.2.2']],
        'no trusted proxies configured' => [['dibs.trusted_proxies' => []], ['CF-Connecting-IP' => '192.0.2.1'], ['CF-Connecting-IP' => '192.0.2.2']],
    ]);

    it('honours the header from a peer inside a trusted proxy range', function (): void {
        config(['dibs-mcp.oauth_ip_limit' => 1, 'dibs.trusted_proxies' => ['172.18.0.0/16']]);
        $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.5']);
        $this->get('/oauth/authorize', ['CF-Connecting-IP' => '192.0.2.1'])->assertStatus(400);

        $this->get('/oauth/authorize', ['CF-Connecting-IP' => '192.0.2.2'])->assertStatus(400);
        $this->get('/oauth/authorize', ['CF-Connecting-IP' => '192.0.2.1'])->assertStatus(429);
    });

    it('ignores the header from an untrusted peer that varies it per request', function (): void {
        config(['dibs-mcp.oauth_ip_limit' => 1, 'dibs.trusted_proxies' => ['172.18.0.0/16']]);
        $this->withServerVariables(['REMOTE_ADDR' => '192.168.1.50']);
        $this->get('/oauth/authorize', ['CF-Connecting-IP' => '192.0.2.1'])->assertStatus(400);

        $this->get('/oauth/authorize', ['CF-Connecting-IP' => '192.0.2.2'])->assertStatus(429);
    });
});
