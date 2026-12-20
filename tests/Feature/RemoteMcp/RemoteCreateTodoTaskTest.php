<?php

declare(strict_types=1);

use App\Actions\CreateTodoIssue;
use App\Mcp\Servers\RemoteTodoServer;
use App\Mcp\Tools\Remote\RemoteCreateTodoTask;
use App\Mcp\Tools\Remote\SetTodoOwnerTool;
use App\Models\GitHubProject;
use App\Models\GitHubRepository;
use App\Models\Issue;
use App\Models\Label;
use App\Models\ProjectField;
use App\Models\ProjectFieldOption;
use App\Services\RemoteMcp\RemoteMcpConfig;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Laravel\Mcp\Request as McpRequest;
use Laravel\Mcp\Response;

beforeEach(function (): void {
    $this->stateDir = sys_get_temp_dir().'/dibs-test-remote-create-'.getmypid().'-'.bin2hex(random_bytes(4));
    config([
        'dibs-mcp.enabled' => true,
        'dibs-mcp.public_base_url' => 'https://dibs.example',
        'dibs-mcp.passphrase_hash' => password_hash('test-passphrase', PASSWORD_BCRYPT, ['cost' => 4]),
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

function remoteCreateContentSnapshot(): array
{
    $snapshot = [];
    foreach (['issues', 'labels', 'issue_label', 'project_items', 'issue_links', 'github_push_queue', 'mcp_write_receipts', 'change_logs'] as $table) {
        $snapshot[$table] = DB::table($table)->get()->toJson();
    }

    return $snapshot;
}

it('declares only the bounded single-create schema', function (): void {
    $tool = app(RemoteCreateTodoTask::class);
    $schema = $tool->toArray()['inputSchema'];
    $fields = array_keys($schema['properties']);
    sort($fields);

    expect($tool->name())->toBe('todo_create')
        ->and($fields)->toBe(['area', 'body', 'groupId', 'idempotencyKey', 'labelIds', 'labelNames', 'parentId', 'title'])
        ->and($schema['required'])->toContain('title');
});

it('creates one durable task and returns its title and body', function (): void {
    RemoteTodoServer::tool(RemoteCreateTodoTask::class, ['title' => 'Remote task', 'body' => 'Durable detail'])
        ->assertOk()->assertHasNoErrors()->assertSee('Remote task')->assertSee('Durable detail');

    $issue = Issue::query()->sole();
    expect($issue->title)->toBe('Remote task')->and($issue->body)->toBe('Durable detail')
        ->and((bool) $issue->is_temporary)->toBeFalse();
});

it('creates knowledge with normalized label names and existing label ids', function (string $kind): void {
    $label = Label::factory()->for($this->repository, 'repository')->create(['name' => 'documentation']);

    RemoteTodoServer::tool(RemoteCreateTodoTask::class, ['title' => 'Finding', 'body' => 'Recorded finding', 'labelNames' => ['  '.strtoupper($kind).'  '], 'labelIds' => [$label->id]])
        ->assertOk()->assertHasNoErrors();

    expect(Issue::query()->sole()->labels->pluck('name')->sort()->values()->all())->toBe(collect([$kind, 'documentation'])->sort()->values()->all());
})->with(['research', 'lesson', 'decision', 'guide']);

it('accepts any non-rule parent kind', function (?string $kind): void {
    $parent = Issue::factory()->for($this->repository, 'repository')->create();
    if ($kind !== null) {
        $parent->labels()->attach(Label::factory()->for($this->repository, 'repository')->create(['name' => $kind]));
    }

    RemoteTodoServer::tool(RemoteCreateTodoTask::class, ['title' => 'Child', 'parentId' => $parent->id])->assertOk()->assertHasNoErrors();
    expect(Issue::query()->where('title', 'Child')->sole()->parent_issue_id)->toBe($parent->id);
})->with([null, 'plan', 'research', 'lesson', 'decision', 'guide']);

it('inherits the parent area and Group when omitted or null', function (bool $explicitNull): void {
    $project = GitHubProject::factory()->create();
    $field = ProjectField::factory()->for($project, 'project')->create(['semantic_key' => 'group']);
    $group = ProjectFieldOption::factory()->for($field, 'field')->create();
    $parent = app(CreateTodoIssue::class)->handle(title: 'Parent', area: $project->id, groupId: $group->id);

    RemoteTodoServer::tool(RemoteCreateTodoTask::class, ['title' => 'Inherited child', 'parentId' => $parent->id, ...($explicitNull ? ['area' => null, 'groupId' => null] : [])])
        ->assertOk()->assertSee($project->title)->assertSee($group->name);

    expect(Issue::query()->where('title', 'Inherited child')->sole()->projectItems->sole()->group_option_id)->toBe($group->id);
})->with([false, true]);

it('uses an explicitly selected area and Group', function (): void {
    $project = GitHubProject::factory()->create();
    $field = ProjectField::factory()->for($project, 'project')->create(['semantic_key' => 'group']);
    $group = ProjectFieldOption::factory()->for($field, 'field')->create();

    RemoteTodoServer::tool(RemoteCreateTodoTask::class, ['title' => 'Assigned', 'area' => $project->id, 'groupId' => $group->id])->assertOk()->assertHasNoErrors();

    $item = Issue::query()->sole()->projectItems->sole();
    expect($item->project_id)->toBe($project->id)->and($item->group_option_id)->toBe($group->id);
});

it('returns the original task on an idempotent retry', function (): void {
    $arguments = ['title' => 'Once', 'body' => 'Original detail', 'idempotencyKey' => 'remote-create-once'];
    RemoteTodoServer::tool(RemoteCreateTodoTask::class, $arguments)->assertOk()->assertHasNoErrors();
    $original = remoteCreateContentSnapshot();

    RemoteTodoServer::tool(RemoteCreateTodoTask::class, $arguments)->assertOk()->assertHasNoErrors()->assertSee('Original detail');

    expect(Issue::query()->count())->toBe(1)->and(remoteCreateContentSnapshot())->toBe($original);
});

it('hides and refuses create directly when its scope or enable flag is absent', function (bool $enabled, array $scopes): void {
    $tool = app(RemoteCreateTodoTask::class);
    config(['dibs-mcp.write_enabled' => $enabled]);
    request()->attributes->set('remote_mcp.scopes', $scopes);
    $before = remoteCreateContentSnapshot();

    expect($tool->shouldRegister())->toBeFalse();
    RemoteTodoServer::tool(RemoteCreateTodoTask::class, ['title' => 'Denied'])->assertHasErrors();
    $response = app()->call([$tool, 'handle'], ['request' => new McpRequest(['title' => 'Denied'])]);

    expect($response)->toBeInstanceOf(Response::class)->and($response->isError())->toBeTrue()
        ->and(remoteCreateContentSnapshot())->toBe($before);
})->with([
    'read scope' => [true, [RemoteMcpConfig::SCOPE_READ]],
    'no scopes' => [true, []],
    'disabled with write scope' => [false, [RemoteMcpConfig::SCOPE_READ, RemoteMcpConfig::SCOPE_WRITE]],
]);

it('refuses normalized rule names before creating any labels', function (string $name): void {
    $before = remoteCreateContentSnapshot();
    RemoteTodoServer::tool(RemoteCreateTodoTask::class, ['title' => 'Forbidden', 'labelNames' => ['new safe label', $name]])->assertHasErrors();
    expect(remoteCreateContentSnapshot())->toBe($before);
})->with(['rule', 'RULE', '  RuLe  ', "\trule\n"]);

it('refuses a rule label id even when mixed with permitted labels', function (): void {
    $rule = Label::factory()->for($this->repository, 'repository')->create(['name' => 'rule']);
    $before = remoteCreateContentSnapshot();
    RemoteTodoServer::tool(RemoteCreateTodoTask::class, ['title' => 'Forbidden', 'labelIds' => [$rule->id], 'labelNames' => ['research']])->assertHasErrors();
    expect(remoteCreateContentSnapshot())->toBe($before);
});

it('refuses a rule parent', function (): void {
    $parent = Issue::factory()->for($this->repository, 'repository')->create();
    $parent->labels()->attach(Label::factory()->for($this->repository, 'repository')->create(['name' => 'rule']));
    $before = remoteCreateContentSnapshot();
    RemoteTodoServer::tool(RemoteCreateTodoTask::class, ['title' => 'Forbidden child', 'parentId' => $parent->id, 'labelNames' => ['new label']])->assertHasErrors();
    expect(remoteCreateContentSnapshot())->toBe($before);
});

it('rejects unsupported fields rather than silently dropping them', function (array $extra): void {
    $before = remoteCreateContentSnapshot();
    RemoteTodoServer::tool(RemoteCreateTodoTask::class, ['title' => 'Forbidden', 'labelNames' => ['new label']] + $extra)->assertHasErrors();
    expect(remoteCreateContentSnapshot())->toBe($before);
})->with([
    'temporary true' => [['temporary' => true]],
    'temporary false' => [['temporary' => false]],
    'batch' => [['tasks' => [['title' => 'Batch child']]]],
    'batch flag' => [['batch' => true]],
    'links' => [['addLinks' => []]],
    'new label alias' => [['newLabelName' => 'rule']],
    'new group' => [['newGroupName' => 'Injected']],
    'priority' => [['priorityId' => 1]],
    'step fields' => [['step' => ['doneWhen' => 'Injected']]],
    'dependencies' => [['blockedBy' => []]],
    'arbitrary field' => [['owner' => 'Injected']],
]);

it('returns handled validation errors without any content mutation', function (array $arguments): void {
    $before = remoteCreateContentSnapshot();
    RemoteTodoServer::tool(RemoteCreateTodoTask::class, $arguments)->assertHasErrors()->assertDontSee('internal server error');
    expect(remoteCreateContentSnapshot())->toBe($before);
})->with([
    'missing title' => [[]],
    'empty title' => [['title' => '   ']],
    'non-string title' => [['title' => ['nested']]],
    'long title' => [['title' => str_repeat('x', 257)]],
    'bad body' => [['title' => 'Bad', 'body' => []]],
    'oversized body' => [['title' => 'Bad', 'body' => str_repeat('x', 65536)]],
    'malformed parent' => [['title' => 'Bad', 'parentId' => []]],
    'missing parent' => [['title' => 'Bad', 'parentId' => 999999, 'labelNames' => ['new label']]],
    'missing area' => [['title' => 'Bad', 'area' => 999999, 'labelNames' => ['new label']]],
    'missing group' => [['title' => 'Bad', 'groupId' => 999999]],
    'invalid label ids' => [['title' => 'Bad', 'labelIds' => ['no']]],
    'missing label' => [['title' => 'Bad', 'labelIds' => [999999], 'labelNames' => ['new label']]],
    'label names scalar' => [['title' => 'Bad', 'labelNames' => 'rule']],
    'label names nested' => [['title' => 'Bad', 'labelNames' => [['rule']]]],
    'label too long' => [['title' => 'Bad', 'labelNames' => [str_repeat('x', 51)]]],
    'key not text' => [['title' => 'Bad', 'idempotencyKey' => []]],
]);

it('shares the rolling write rate limit with other remote tools', function (): void {
    config(['dibs-mcp.write_rate_limit' => 2]);
    $issue = Issue::factory()->for($this->repository, 'repository')->create();
    RemoteTodoServer::tool(SetTodoOwnerTool::class, ['id' => $issue->id, 'owner' => 'First'])->assertOk()->assertHasNoErrors();
    RemoteTodoServer::tool(RemoteCreateTodoTask::class, ['title' => 'Second'])->assertOk()->assertHasNoErrors();
    $before = remoteCreateContentSnapshot();
    RemoteTodoServer::tool(RemoteCreateTodoTask::class, ['title' => 'Over limit'])->assertHasErrors(['rate limit']);
    expect(remoteCreateContentSnapshot())->toBe($before);
    RemoteTodoServer::tool(SetTodoOwnerTool::class, ['id' => $issue->id, 'owner' => 'Over limit'])->assertHasErrors(['rate limit']);
    expect($issue->refresh()->owner)->toBe('First');
    $this->travel(601)->seconds();
    RemoteTodoServer::tool(RemoteCreateTodoTask::class, ['title' => 'After window'])->assertOk()->assertHasNoErrors();
});
