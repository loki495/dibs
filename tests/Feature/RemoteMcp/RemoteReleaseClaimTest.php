<?php

declare(strict_types=1);

use App\Actions\ClaimTaskForAgent;
use App\Mcp\Servers\RemoteTodoServer;
use App\Mcp\Tools\Remote\RemoteReleaseTodoClaimTool;
use App\Mcp\Tools\Remote\SetTodoOwnerTool;
use App\Models\ChangeLog;
use App\Models\Comment;
use App\Models\GitHubRepository;
use App\Models\Issue;
use App\Models\Label;
use App\Models\TaskClaim;
use App\Services\Process\LinuxProcessLiveness;
use App\Services\RemoteMcp\RemoteMcpConfig;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\Fluent\AssertableJson;
use Laravel\Mcp\Request as McpRequest;
use Laravel\Mcp\Response;

beforeEach(function (): void {
    $this->stateDir = sys_get_temp_dir().'/dibs-test-remote-release-'.getmypid().'-'.bin2hex(random_bytes(4));
    config([
        'dibs-mcp.enabled' => true,
        'dibs-mcp.public_base_url' => 'https://dibs.example',
        'dibs-mcp.passphrase_hash' => password_hash('release-passphrase', PASSWORD_BCRYPT, ['cost' => 4]),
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

function remoteReleaseSnapshot(): array
{
    $snapshot = [];
    foreach (['issues', 'task_claims', 'agent_sessions', 'comments', 'github_push_queue', 'change_logs'] as $table) {
        $snapshot[$table] = DB::table($table)->get()->toJson();
    }

    return $snapshot;
}

function remoteReleaseFixture(bool $expired = false): array
{
    $issue = Issue::factory()->for(test()->repository, 'repository')->create();
    $result = app(ClaimTaskForAgent::class)->handle($issue, 'local-test-holder', getmypid(), 30);
    expect($result['claim']->agentSession->is_verified_live)->toBeTrue();
    if ($expired) {
        $result['claim']->update(['expires_at' => now()->subMinute()]);
    }

    return [$issue, $result['claim'], $result['capability_token']];
}

function remoteReleaseLiveness(TaskClaim $claim, ?bool $alive): void
{
    $session = $claim->agentSession;
    test()->mock(LinuxProcessLiveness::class)->shouldReceive('currentlyAlive')
        ->with($session->pid, Mockery::on(fn (Carbon $started): bool => $started->equalTo($session->process_started_at)))
        ->andReturn($alive);
}

it('exposes only issueId and required note in the remote release schema', function (): void {
    $tool = app(RemoteReleaseTodoClaimTool::class);
    $schema = $tool->toArray()['inputSchema'];
    $fields = array_keys($schema['properties']);
    sort($fields);
    expect($tool->name())->toBe('todo_release_claim')->and($fields)->toBe(['issueId', 'note'])
        ->and($schema['required'])->toContain('issueId', 'note');
});

it('releases a strictly expired lease even if the holder is alive or unverifiable', function (?bool $alive): void {
    [$issue, $claim, $token] = remoteReleaseFixture(expired: true);
    remoteReleaseLiveness($claim, $alive);
    $expiry = $claim->expires_at->toIso8601String();

    RemoteTodoServer::tool(RemoteReleaseTodoClaimTool::class, ['issueId' => $issue->id, 'note' => 'Expired holder; safe to resume.'])
        ->assertOk()->assertHasNoErrors()->assertDontSee($token)
        ->assertStructuredContent(fn (AssertableJson $json) => $json->where('issueId', $issue->id)->where('claimId', $claim->id)->where('released', true));

    expect($claim->refresh()->released_at)->not->toBeNull()->and($claim->end_reason)->toBe(TaskClaim::END_STALE)
        ->and($claim->expires_at->toIso8601String())->toBe($expiry)
        ->and(TaskClaim::query()->count())->toBe(1)
        ->and($issue->refresh()->state)->toBe('OPEN')
        ->and($issue->comments()->sole()->body)->toBe('Expired holder; safe to resume.')
        ->and($issue->comments()->sole()->kind)->not->toBe(Comment::KIND_CLOSING);
})->with([true, null]);

it('releases an unexpired claim only after direct verification of the exact holder identity as dead', function (): void {
    [$issue, $claim, $token] = remoteReleaseFixture();
    $session = $claim->agentSession;
    $this->mock(LinuxProcessLiveness::class)->shouldReceive('currentlyAlive')->once()
        ->with($session->pid, Mockery::on(fn (Carbon $started): bool => $started->equalTo($session->process_started_at)))
        ->andReturn(false);
    RemoteTodoServer::tool(RemoteReleaseTodoClaimTool::class, ['issueId' => $issue->id, 'note' => 'Verified process is gone.'])
        ->assertOk()->assertHasNoErrors()->assertDontSee($token);
    expect($claim->refresh()->released_at)->not->toBeNull()->and($claim->end_reason)->toBe(TaskClaim::END_DEAD)
        ->and(TaskClaim::query()->count())->toBe(1)->and($issue->comments()->sole()->body)->toBe('Verified process is gone.');
});

it('never authorizes an unexpired claim from watcher recorded dead when direct checking is live or unknown', function (?bool $alive): void {
    [$issue, $claim] = remoteReleaseFixture();
    $claim->update(['liveness_alive' => false, 'liveness_checked_at' => now()]);
    remoteReleaseLiveness($claim, $alive);
    $before = remoteReleaseSnapshot();
    RemoteTodoServer::tool(RemoteReleaseTodoClaimTool::class, ['issueId' => $issue->id, 'note' => 'Do not release.'])->assertHasErrors();
    expect(remoteReleaseSnapshot())->toBe($before);
})->with([true, null]);

it('does not interpret an originally unverified process as confirmed dead', function (): void {
    [$issue, $claim] = remoteReleaseFixture();
    $claim->agentSession->update(['is_verified_live' => false, 'process_started_at' => null]);
    $before = remoteReleaseSnapshot();
    RemoteTodoServer::tool(RemoteReleaseTodoClaimTool::class, ['issueId' => $issue->id, 'note' => 'Unverified holder.'])->assertHasErrors();
    expect(remoteReleaseSnapshot())->toBe($before);
});

it('does not treat lease expiry equal to now as strictly past', function (): void {
    $this->freezeSecond();
    [$issue, $claim] = remoteReleaseFixture();
    $claim->update(['expires_at' => now()]);
    remoteReleaseLiveness($claim, true);
    $before = remoteReleaseSnapshot();
    RemoteTodoServer::tool(RemoteReleaseTodoClaimTool::class, ['issueId' => $issue->id, 'note' => 'Boundary.'])->assertHasErrors();
    expect(remoteReleaseSnapshot())->toBe($before);
});

it('accepts a note of exactly the maximum length', function (): void {
    [$issue, $claim] = remoteReleaseFixture(expired: true);
    RemoteTodoServer::tool(RemoteReleaseTodoClaimTool::class, ['issueId' => $issue->id, 'note' => str_repeat('x', 65535)])->assertOk()->assertHasNoErrors();
    expect($claim->refresh()->released_at)->not->toBeNull()->and($issue->comments()->sole()->body)->toHaveLength(65535);
});

it('adds no duplicate note on a repeated release request', function (): void {
    [$issue, $claim] = remoteReleaseFixture(expired: true);
    RemoteTodoServer::tool(RemoteReleaseTodoClaimTool::class, ['issueId' => $issue->id, 'note' => 'Original release.'])->assertOk()->assertHasNoErrors();
    $before = remoteReleaseSnapshot();
    RemoteTodoServer::tool(RemoteReleaseTodoClaimTool::class, ['issueId' => $issue->id, 'note' => 'Retry.']);
    expect(remoteReleaseSnapshot())->toBe($before)->and($claim->refresh()->released_at)->not->toBeNull()
        ->and($issue->comments()->sole()->body)->toBe('Original release.');
});

it('refuses unavailable temporary and rule records without releasing their claims', function (string $kind): void {
    [$issue, $claim] = remoteReleaseFixture(expired: true);
    if ($kind === 'unavailable') {
        $issue->update(['is_available' => false]);
    } elseif ($kind === 'temporary') {
        $issue->update(['is_temporary' => true]);
    } else {
        $issue->labels()->attach(Label::factory()->for($this->repository, 'repository')->create(['name' => 'rule', 'is_available' => $kind === 'rule']));
    }
    $before = remoteReleaseSnapshot();
    RemoteTodoServer::tool(RemoteReleaseTodoClaimTool::class, ['issueId' => $issue->id, 'note' => 'Forbidden.'])->assertHasErrors();
    expect(remoteReleaseSnapshot())->toBe($before)->and($claim->refresh()->released_at)->toBeNull();
})->with(['unavailable', 'temporary', 'rule', 'unavailable rule label']);

it('returns handled errors for missing issue or missing unreleased claim', function (string $kind): void {
    $issue = Issue::factory()->for($this->repository, 'repository')->create();
    $before = remoteReleaseSnapshot();
    RemoteTodoServer::tool(RemoteReleaseTodoClaimTool::class, ['issueId' => $kind === 'missing issue' ? 999999 : $issue->id, 'note' => 'Attempt.'])
        ->assertHasErrors()->assertDontSee('internal server error');
    expect(remoteReleaseSnapshot())->toBe($before);
})->with(['missing issue', 'missing claim']);

it('requires an issue id before attempting a release', function (): void {
    $before = remoteReleaseSnapshot();
    RemoteTodoServer::tool(RemoteReleaseTodoClaimTool::class, ['note' => 'Missing id.'])->assertHasErrors();
    expect(remoteReleaseSnapshot())->toBe($before);
});

it('rejects malformed arguments before changing the claim', function (array $override): void {
    [$issue] = remoteReleaseFixture(expired: true);
    $before = remoteReleaseSnapshot();
    RemoteTodoServer::tool(RemoteReleaseTodoClaimTool::class, $override + ['issueId' => $issue->id])
        ->assertHasErrors()->assertDontSee('internal server error');
    expect(remoteReleaseSnapshot())->toBe($before);
})->with([
    'missing note' => [[]], 'blank note' => [['note' => '   ']], 'null note' => [['note' => null]],
    'nested note' => [['note' => ['text']]], 'long note' => [['note' => str_repeat('x', 65536)]],
    'nested id' => [['issueId' => [], 'note' => 'Attempt.']], 'zero id' => [['issueId' => 0, 'note' => 'Attempt.']],
]);

it('rejects extra mutation and identity fields rather than trusting caller supplied state', function (array $extra): void {
    [$issue] = remoteReleaseFixture(expired: true);
    $before = remoteReleaseSnapshot();
    RemoteTodoServer::tool(RemoteReleaseTodoClaimTool::class, ['issueId' => $issue->id, 'note' => 'Attempt.'] + $extra)->assertHasErrors();
    expect(remoteReleaseSnapshot())->toBe($before);
})->with([
    'force' => [['force' => true]], 'pid' => [['pid' => 999999]], 'claim id' => [['claimId' => 1]],
    'capability' => [['capabilityToken' => 'caller-token']], 'lease' => [['leaseMinutes' => 30]],
    'watcher result' => [['liveness_alive' => false]], 'batch' => [['items' => []]],
]);

it('hides release and refuses direct calls without enabled write scope', function (bool $enabled, array $scopes): void {
    [$issue] = remoteReleaseFixture(expired: true);
    $tool = app(RemoteReleaseTodoClaimTool::class);
    config(['dibs-mcp.write_enabled' => $enabled]);
    request()->attributes->set('remote_mcp.scopes', $scopes);
    $before = remoteReleaseSnapshot();
    expect($tool->shouldRegister())->toBeFalse();
    RemoteTodoServer::tool(RemoteReleaseTodoClaimTool::class, ['issueId' => $issue->id, 'note' => 'Denied.'])->assertHasErrors();
    $response = app()->call([$tool, 'handle'], ['request' => new McpRequest(['issueId' => $issue->id, 'note' => 'Denied.'])]);
    expect($response)->toBeInstanceOf(Response::class)->and($response->isError())->toBeTrue()->and(remoteReleaseSnapshot())->toBe($before);
})->with([
    'read only' => [true, [RemoteMcpConfig::SCOPE_READ]],
    'disabled' => [false, [RemoteMcpConfig::SCOPE_READ, RemoteMcpConfig::SCOPE_WRITE]],
]);

it('rolls back release and audit when saving the required note fails', function (): void {
    [$issue] = remoteReleaseFixture(expired: true);
    $before = remoteReleaseSnapshot();
    DB::statement("CREATE TEMP TRIGGER reject_release_note BEFORE INSERT ON comments BEGIN SELECT RAISE(ABORT, 'forced note failure'); END");
    try {
        $failed = false;
        try {
            $failed = app()->call([app(RemoteReleaseTodoClaimTool::class), 'handle'], ['request' => new McpRequest(['issueId' => $issue->id, 'note' => 'Atomic release.'])])->isError();
        } catch (QueryException) {
            $failed = true;
        }
        expect($failed)->toBeTrue()->and(remoteReleaseSnapshot())->toBe($before);
    } finally {
        DB::statement('DROP TRIGGER reject_release_note');
    }
});

it('shares the remote write rate window', function (): void {
    config(['dibs-mcp.write_rate_limit' => 1]);
    [$issue, $claim] = remoteReleaseFixture(expired: true);
    RemoteTodoServer::tool(SetTodoOwnerTool::class, ['id' => $issue->id, 'owner' => 'First'])->assertOk()->assertHasNoErrors();
    $before = remoteReleaseSnapshot();
    RemoteTodoServer::tool(RemoteReleaseTodoClaimTool::class, ['issueId' => $issue->id, 'note' => 'Wait.'])->assertHasErrors(['rate limit']);
    expect(remoteReleaseSnapshot())->toBe($before);
    $this->travel(601)->seconds();
    RemoteTodoServer::tool(RemoteReleaseTodoClaimTool::class, ['issueId' => $issue->id, 'note' => 'Allowed.'])->assertOk()->assertHasNoErrors();
    expect($claim->refresh()->released_at)->not->toBeNull();
});

it('records release and note activity as the authenticated remote actor without session secrets', function (): void {
    [$issue, $claim, $token] = remoteReleaseFixture(expired: true);
    $since = ChangeLog::query()->max('id') ?? 0;
    RemoteTodoServer::tool(RemoteReleaseTodoClaimTool::class, ['issueId' => $issue->id, 'note' => 'Audited release.'])
        ->assertOk()->assertHasNoErrors()->assertDontSee($token)->assertDontSee('capability_token')->assertDontSee('capabilityToken');
    $entries = ChangeLog::query()->where('id', '>', $since)->get();
    expect($entries)->not->toBeEmpty();
    foreach ($entries as $entry) {
        expect($entry->actor_label)->toStartWith('mcp-remote:');
    }
    expect($issue->comments()->sole()->body)->toBe('Audited release.')
        ->and($claim->refresh()->released_at)->not->toBeNull();
});
