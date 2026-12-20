<?php

declare(strict_types=1);

use App\Mcp\Servers\RemoteTodoServer;
use App\Mcp\Tools\Remote\RemoteCloseTodoTool;
use App\Mcp\Tools\Remote\RemoteReopenTodoTool;
use App\Mcp\Tools\Remote\SetTodoOwnerTool;
use App\Models\ChangeLog;
use App\Models\Comment;
use App\Models\GitHubPushQueueItem;
use App\Models\GitHubRepository;
use App\Models\Issue;
use App\Models\Label;
use App\Models\McpCallLog;
use App\Services\RemoteMcp\OAuthServer;
use App\Services\RemoteMcp\RemoteMcpConfig;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Laravel\Mcp\Request as McpRequest;
use Laravel\Mcp\Response;

beforeEach(function (): void {
    $this->stateDir = sys_get_temp_dir().'/dibs-test-remote-state-'.getmypid().'-'.bin2hex(random_bytes(4));
    config([
        'dibs-mcp.enabled' => true,
        'dibs-mcp.public_base_url' => 'https://dibs.example',
        'dibs-mcp.passphrase_hash' => password_hash('state-passphrase', PASSWORD_BCRYPT, ['cost' => 4]),
        'dibs-mcp.allowed_redirect_uris' => 'https://client.example/callback',
        'dibs-mcp.write_enabled' => true,
        'dibs-mcp.state_dir' => $this->stateDir,
    ]);
    request()->attributes->set('remote_mcp.client_id', 'abcdef0123456789');
    request()->attributes->set('remote_mcp.scopes', [RemoteMcpConfig::SCOPE_READ, RemoteMcpConfig::SCOPE_WRITE]);
    $this->repository = GitHubRepository::factory()->create(['owner' => config('github.owner'), 'name' => config('github.repository'), 'full_name' => config('github.owner').'/'.config('github.repository')]);
});

afterEach(function (): void {
    File::deleteDirectory($this->stateDir);
});

function remoteStateSnapshot(): array
{
    $snapshot = [];
    foreach (['issues', 'comments', 'github_push_queue', 'change_logs'] as $table) {
        $snapshot[$table] = DB::table($table)->get()->toJson();
    }

    return $snapshot;
}

function remoteStateIssue(string $tool, array $attributes = []): Issue
{
    return Issue::factory()->for(test()->repository, 'repository')->create($attributes + [
        'state' => $tool === RemoteCloseTodoTool::class ? 'OPEN' : 'CLOSED',
        'state_reason' => $tool === RemoteCloseTodoTool::class ? null : 'COMPLETED',
    ]);
}

function remoteStateToken(): string
{
    $server = app(OAuthServer::class);
    $client = $server->register((string) json_encode(['redirect_uris' => ['https://client.example/callback']]), 'application/json')['client_id'];
    $verifier = str_repeat('v', 64);
    $form = $server->authorizeForm([
        'client_id' => $client, 'redirect_uri' => 'https://client.example/callback', 'response_type' => 'code',
        'code_challenge_method' => 'S256',
        'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
    ]);
    $approved = $server->authorizeSubmit(['request_id' => $form['_view']['request_id'], 'passphrase' => 'state-passphrase', 'decision' => 'approve', 'grant_write' => '1'], null);
    parse_str((string) parse_url($approved['_location'], PHP_URL_QUERY), $query);

    return $server->token([
        'grant_type' => 'authorization_code', 'code' => $query['code'], 'redirect_uri' => 'https://client.example/callback',
        'client_id' => $client, 'code_verifier' => $verifier,
    ], 'application/x-www-form-urlencoded')['access_token'];
}

it('declares bounded close and reopen schemas with required issue and note', function (string $tool, string $name, array $fields): void {
    $instance = app($tool);
    $schema = $instance->toArray()['inputSchema'];
    $actual = array_keys($schema['properties']);
    sort($actual);
    expect($instance->name())->toBe($name)->and($actual)->toBe($fields)
        ->and($schema['required'])->toContain('issueId', 'note');
})->with([
    [RemoteCloseTodoTool::class, 'todo_close', ['issueId', 'note', 'reason']],
    [RemoteReopenTodoTool::class, 'todo_reopen', ['issueId', 'note']],
]);

it('closes a durable issue with its closing note and reason', function (?string $reason): void {
    $issue = remoteStateIssue(RemoteCloseTodoTool::class);
    $expected = $reason ?? 'COMPLETED';
    RemoteTodoServer::tool(RemoteCloseTodoTool::class, ['issueId' => $issue->id, 'note' => 'Finished the work.', ...($reason === null ? [] : ['reason' => $reason])])
        ->assertOk()->assertHasNoErrors()->assertSee('Finished the work.')->assertSee('"state":"CLOSED"');

    $comment = $issue->comments()->sole();
    expect($issue->refresh()->state)->toBe('CLOSED')->and($issue->state_reason)->toBe($expected)
        ->and($issue->closed_at)->not->toBeNull()
        ->and($comment->body)->toBe('Finished the work.')->and($comment->kind)->toBe(Comment::KIND_CLOSING)
        ->and(GitHubPushQueueItem::query()->where('operation', 'close_issue')->where('target_id', $issue->id)->sole()->payload)->toBe(['stateReason' => $expected]);
})->with([null, 'COMPLETED', 'NOT_PLANNED']);

it('reopens a durable issue with an ordinary note and clears its closing state', function (): void {
    $issue = remoteStateIssue(RemoteReopenTodoTool::class, ['closed_at' => now()->subDay()]);
    RemoteTodoServer::tool(RemoteReopenTodoTool::class, ['issueId' => $issue->id, 'note' => 'More work is needed.'])
        ->assertOk()->assertHasNoErrors()->assertSee('"state":"OPEN"')->assertSee('"closing":null');

    $comment = $issue->comments()->sole();
    expect($issue->refresh()->state)->toBe('OPEN')->and($issue->state_reason)->toBeNull()->and($issue->closed_at)->toBeNull()
        ->and($comment->body)->toBe('More work is needed.')->and($comment->kind)->not->toBe(Comment::KIND_CLOSING)
        ->and(GitHubPushQueueItem::query()->where('operation', 'reopen_issue')->where('target_id', $issue->id)->count())->toBe(1);
});

it('keeps the original note and adds no duplicate note on retry', function (string $tool): void {
    $issue = remoteStateIssue($tool);
    RemoteTodoServer::tool($tool, ['issueId' => $issue->id, 'note' => 'Original note.'])->assertOk()->assertHasNoErrors();
    RemoteTodoServer::tool($tool, ['issueId' => $issue->id, 'note' => 'Retry note.'])->assertOk()->assertHasNoErrors();
    expect($issue->comments()->count())->toBe(1)->and($issue->comments()->sole()->body)->toBe('Original note.');
})->with([RemoteCloseTodoTool::class, RemoteReopenTodoTool::class]);

it('does not add a reopen note to an already open issue', function (): void {
    $issue = remoteStateIssue(RemoteReopenTodoTool::class, ['state' => 'OPEN', 'state_reason' => null]);
    RemoteTodoServer::tool(RemoteReopenTodoTool::class, ['issueId' => $issue->id, 'note' => 'Retry.'])->assertOk()->assertHasNoErrors();
    expect($issue->comments()->count())->toBe(0)->and($issue->refresh()->state)->toBe('OPEN');
});

it('requires a nonblank bounded note before either state transition', function (string $tool, array $override): void {
    $issue = remoteStateIssue($tool);
    $before = remoteStateSnapshot();
    RemoteTodoServer::tool($tool, $override + ['issueId' => $issue->id])->assertHasErrors()->assertDontSee('internal server error');
    expect(remoteStateSnapshot())->toBe($before);
})->with([RemoteCloseTodoTool::class, RemoteReopenTodoTool::class])->with([
    'missing' => [[]], 'blank' => [['note' => '   ']], 'null' => [['note' => null]],
    'nested' => [['note' => ['text']]], 'oversized' => [['note' => str_repeat('x', 65536)]],
]);

it('accepts a note of exactly the maximum length', function (string $tool): void {
    $issue = remoteStateIssue($tool);
    RemoteTodoServer::tool($tool, ['issueId' => $issue->id, 'note' => str_repeat('x', 65535)])->assertOk()->assertHasNoErrors();
    expect($issue->comments()->sole()->body)->toHaveLength(65535);
})->with([RemoteCloseTodoTool::class, RemoteReopenTodoTool::class]);

it('refuses invalid close reasons without state or note changes', function (mixed $reason): void {
    $issue = remoteStateIssue(RemoteCloseTodoTool::class);
    $before = remoteStateSnapshot();
    RemoteTodoServer::tool(RemoteCloseTodoTool::class, ['issueId' => $issue->id, 'note' => 'Attempt.', 'reason' => $reason])->assertHasErrors();
    expect(remoteStateSnapshot())->toBe($before);
})->with(['DONE', '', ['nested']]);

it('refuses unavailable temporary and rule records without mutation', function (string $tool, string $kind): void {
    $issue = remoteStateIssue($tool, match ($kind) {
        'unavailable' => ['is_available' => false],
        'temporary' => ['is_temporary' => true],
        default => [],
    });
    if ($kind === 'rule' || $kind === 'unavailable rule label') {
        $issue->labels()->attach(Label::factory()->for($this->repository, 'repository')->create(['name' => 'rule', 'is_available' => $kind === 'rule']));
    }
    $before = remoteStateSnapshot();
    RemoteTodoServer::tool($tool, ['issueId' => $issue->id, 'note' => 'Attempt.'])->assertHasErrors();
    expect(remoteStateSnapshot())->toBe($before)->and(Issue::query()->find($issue->id))->not->toBeNull();
})->with([RemoteCloseTodoTool::class, RemoteReopenTodoTool::class])->with(['unavailable', 'temporary', 'rule', 'unavailable rule label']);

it('returns handled errors for missing or malformed issue ids', function (string $tool, array $override): void {
    $before = remoteStateSnapshot();
    RemoteTodoServer::tool($tool, $override + ['note' => 'Attempt.'])->assertHasErrors()->assertDontSee('internal server error');
    expect(remoteStateSnapshot())->toBe($before);
})->with([RemoteCloseTodoTool::class, RemoteReopenTodoTool::class])->with([
    'absent' => [[]], 'missing' => [['issueId' => 999999]], 'nested' => [['issueId' => []]],
]);

it('rejects unsupported write fields instead of ignoring them', function (string $tool, array $extra): void {
    $issue = remoteStateIssue($tool);
    $before = remoteStateSnapshot();
    RemoteTodoServer::tool($tool, ['issueId' => $issue->id, 'note' => 'Attempt.'] + $extra)->assertHasErrors();
    expect(remoteStateSnapshot())->toBe($before);
})->with([RemoteCloseTodoTool::class, RemoteReopenTodoTool::class])->with([
    'body' => [['body' => 'Replacement']], 'batch' => [['items' => []]],
    'force' => [['force' => true]], 'references' => [['references' => ['link']]],
]);

it('rejects a close-only reason on reopen', function (): void {
    $issue = remoteStateIssue(RemoteReopenTodoTool::class);
    $before = remoteStateSnapshot();
    RemoteTodoServer::tool(RemoteReopenTodoTool::class, ['issueId' => $issue->id, 'note' => 'Attempt.', 'reason' => 'COMPLETED'])->assertHasErrors();
    expect(remoteStateSnapshot())->toBe($before);
});

it('hides and rechecks authorization on direct handler invocation', function (string $tool, bool $enabled, array $scopes): void {
    $instance = app($tool);
    $issue = remoteStateIssue($tool);
    config(['dibs-mcp.write_enabled' => $enabled]);
    request()->attributes->set('remote_mcp.scopes', $scopes);
    $before = remoteStateSnapshot();
    expect($instance->shouldRegister())->toBeFalse();
    RemoteTodoServer::tool($tool, ['issueId' => $issue->id, 'note' => 'Denied.'])->assertHasErrors();
    $response = app()->call([$instance, 'handle'], ['request' => new McpRequest(['issueId' => $issue->id, 'note' => 'Denied.'])]);
    expect($response)->toBeInstanceOf(Response::class)->and($response->isError())->toBeTrue()->and(remoteStateSnapshot())->toBe($before);
})->with([RemoteCloseTodoTool::class, RemoteReopenTodoTool::class])->with([
    'read only' => [true, [RemoteMcpConfig::SCOPE_READ]],
    'disabled' => [false, [RemoteMcpConfig::SCOPE_READ, RemoteMcpConfig::SCOPE_WRITE]],
]);

it('rolls back state queue and audit when persisting the note fails', function (string $tool): void {
    $issue = remoteStateIssue($tool);
    $before = remoteStateSnapshot();
    DB::statement("CREATE TEMP TRIGGER reject_state_note BEFORE INSERT ON comments BEGIN SELECT RAISE(ABORT, 'forced note failure'); END");
    try {
        $failed = false;
        try {
            $failed = app()->call([app($tool), 'handle'], ['request' => new McpRequest(['issueId' => $issue->id, 'note' => 'Must persist atomically.'])])->isError();
        } catch (QueryException) {
            $failed = true;
        }
        expect($failed)->toBeTrue()->and(remoteStateSnapshot())->toBe($before);
    } finally {
        DB::statement('DROP TRIGGER reject_state_note');
    }
})->with([RemoteCloseTodoTool::class, RemoteReopenTodoTool::class]);

it('shares the write rate limit with other remote tools', function (string $tool): void {
    config(['dibs-mcp.write_rate_limit' => 1]);
    $issue = remoteStateIssue($tool);
    RemoteTodoServer::tool(SetTodoOwnerTool::class, ['id' => $issue->id, 'owner' => 'First'])->assertOk()->assertHasNoErrors();
    $before = remoteStateSnapshot();
    RemoteTodoServer::tool($tool, ['issueId' => $issue->id, 'note' => 'Rate limited.'])->assertHasErrors(['rate limit']);
    expect(remoteStateSnapshot())->toBe($before);
    $this->travel(601)->seconds();
    RemoteTodoServer::tool($tool, ['issueId' => $issue->id, 'note' => 'Allowed.'])->assertOk()->assertHasNoErrors();
})->with([RemoteCloseTodoTool::class, RemoteReopenTodoTool::class]);

it('audits remote state transitions as the authenticated remote client', function (string $tool, string $name): void {
    $issue = remoteStateIssue($tool);
    $token = remoteStateToken();
    $message = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => ['issueId' => $issue->id, 'note' => 'Audited note.'], '_meta' => ['clientInfo' => ['name' => 'spoofed-local-agent']]]];
    $headers = $this->transformHeadersToServerVars(['Content-Type' => 'application/json', 'Accept' => 'application/json, text/event-stream', 'Authorization' => 'Bearer '.$token]);
    $this->call('POST', '/mcp', [], [], [], $headers, (string) json_encode($message))->assertOk()->assertJsonPath('result.isError', false);
    expect(McpCallLog::query()->where('tool', $name)->sole()->agent_label)->toStartWith('mcp-remote:')->toHaveLength(19)
        ->and(ChangeLog::query()->where('subject_id', $issue->id)->whereIn('action', ['CloseTodoIssue', 'ReopenTodoIssue'])->sole()->actor_label)->toStartWith('mcp-remote:');
})->with([[RemoteCloseTodoTool::class, 'todo_close'], [RemoteReopenTodoTool::class, 'todo_reopen']]);
