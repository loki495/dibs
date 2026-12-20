<?php

declare(strict_types=1);

use App\Actions\ChangeRemoteTodoLabels;
use App\Actions\CreateLabel;
use App\Exceptions\TodoValidationException;
use App\Mcp\Servers\RemoteTodoServer;
use App\Mcp\Tools\Remote\RemoteCreateLabelTool;
use App\Mcp\Tools\Remote\RemoteUpdateLabelsTool;
use App\Mcp\Tools\Remote\SetTodoOwnerTool;
use App\Models\ChangeLog;
use App\Models\GitHubPushQueueItem;
use App\Models\GitHubRepository;
use App\Models\Issue;
use App\Models\Label;
use App\Services\RemoteMcp\RemoteMcpConfig;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\Fluent\AssertableJson;
use Laravel\Mcp\Request as McpRequest;
use Laravel\Mcp\Response;

beforeEach(function (): void {
    $this->stateDir = sys_get_temp_dir().'/dibs-test-remote-labels-'.getmypid().'-'.bin2hex(random_bytes(4));
    config([
        'dibs-mcp.enabled' => true,
        'dibs-mcp.public_base_url' => 'https://dibs.example',
        'dibs-mcp.passphrase_hash' => password_hash('labels-passphrase', PASSWORD_BCRYPT, ['cost' => 4]),
        'dibs-mcp.write_enabled' => true,
        'dibs-mcp.state_dir' => $this->stateDir,
    ]);
    request()->attributes->set('remote_mcp.client_id', 'abcdef0123456789');
    request()->attributes->set('remote_mcp.scopes', [RemoteMcpConfig::SCOPE_READ, RemoteMcpConfig::SCOPE_WRITE]);
    $this->repository = GitHubRepository::factory()->create([
        'owner' => config('github.owner'), 'name' => config('github.repository'),
        'full_name' => config('github.owner').'/'.config('github.repository'),
    ]);
    $this->issue = Issue::factory()->for($this->repository, 'repository')->create();
});

afterEach(function (): void {
    File::deleteDirectory($this->stateDir);
});

/** State whose equality proves a refused call made no content, label, queue or audit writes. */
function remoteLabelSnapshot(): array
{
    return [
        Issue::query()->orderBy('id')->get()->toArray(),
        Label::query()->orderBy('id')->get()->toArray(),
        DB::table('issue_label')->orderBy('issue_id')->orderBy('label_id')->get()->map(fn (object $row): array => (array) $row)->all(),
        GitHubPushQueueItem::query()->orderBy('id')->get()->toArray(),
        ChangeLog::query()->orderBy('id')->get()->toArray(),
    ];
}

describe('remote label write gates', function (): void {
    it('hides and refuses direct handler invocation when permission is revoked', function (string $toolClass, string $gate): void {
        $label = Label::factory()->for($this->repository, 'repository')->create();
        $tool = app($toolClass);
        expect($tool->shouldRegister())->toBeTrue();
        if ($gate === 'scope') {
            request()->attributes->set('remote_mcp.scopes', [RemoteMcpConfig::SCOPE_READ]);
        } else {
            config(['dibs-mcp.write_enabled' => false]);
        }
        $before = remoteLabelSnapshot();
        $response = app()->call([$tool, 'handle'], ['request' => new McpRequest([
            'name' => 'new label', 'issueId' => $this->issue->id, 'addLabelIds' => [$label->id],
        ])]);

        expect($tool->shouldRegister())->toBeFalse()
            ->and($response)->toBeInstanceOf(Response::class)
            ->and($response->isError())->toBeTrue()
            ->and(remoteLabelSnapshot())->toBe($before);
    })->with([
        'create scope' => [RemoteCreateLabelTool::class, 'scope'],
        'create disabled' => [RemoteCreateLabelTool::class, 'disabled'],
        'update scope' => [RemoteUpdateLabelsTool::class, 'scope'],
        'update disabled' => [RemoteUpdateLabelsTool::class, 'disabled'],
    ]);
});

describe('todo_create_label', function (): void {
    it('creates a standalone normalized label with its description and returns its identity', function (): void {
        $response = RemoteTodoServer::tool(RemoteCreateLabelTool::class, ['name' => '  Needs   Research  ', 'description' => 'Why this label exists'])
            ->assertOk()->assertHasNoErrors();

        $label = Label::query()->sole();
        expect($label->name)->toBe('needs research')
            ->and($label->description)->toBe('Why this label exists')
            ->and($label->repository_id)->toBe($this->repository->id)
            ->and($label->issues()->count())->toBe(0)
            ->and(ChangeLog::query()->where('subject_type', 'label')->where('subject_id', $label->id)->exists())->toBeTrue();
        $response->assertStructuredContent(function (AssertableJson $json) use ($label): void {
            $json->where('id', $label->id)->where('name', 'needs research')->where('description', 'Why this label exists')->etc();
        });
    });

    it('refuses creating a label in an unavailable repository without mutation', function (): void {
        $this->repository->update(['is_available' => false]);
        $before = remoteLabelSnapshot();

        RemoteTodoServer::tool(RemoteCreateLabelTool::class, ['name' => 'unavailable label'])->assertHasErrors();

        expect(remoteLabelSnapshot())->toBe($before);
    });

    it('allows omitted or null descriptions', function (array $arguments): void {
        RemoteTodoServer::tool(RemoteCreateLabelTool::class, ['name' => 'next'] + $arguments)->assertOk()->assertHasNoErrors();
        expect(Label::query()->sole()->description)->toBeNull();
    })->with(['omitted' => [[]], 'null' => [['description' => null]]]);

    it('refuses invalid creation without mutation', function (array $arguments): void {
        Label::factory()->for($this->repository, 'repository')->create(['name' => 'needs research']);
        $before = remoteLabelSnapshot();

        RemoteTodoServer::tool(RemoteCreateLabelTool::class, $arguments)->assertHasErrors();

        expect(remoteLabelSnapshot())->toBe($before);
    })->with([
        'missing name' => [[]],
        'blank' => [['name' => '   ']],
        'normalized duplicate' => [['name' => ' Needs   Research ']],
        'rule' => [['name' => '  RuLe  ']],
        'name too long' => [['name' => str_repeat('a', 51)]],
        'description too long' => [['name' => 'valid', 'description' => str_repeat('x', 101)]],
        'description wrong type' => [['name' => 'valid', 'description' => []]],
    ]);

    it('persists optional descriptions through the shared action and its create queue payload', function (): void {
        $label = app(CreateLabel::class)->handle(name: ' Action   Label ', description: 'Shared description');

        expect($label->refresh()->description)->toBe('Shared description')
            ->and($label->name)->toBe('action label')
            ->and(GitHubPushQueueItem::query()->where('operation', 'create_label')->sole()->payload['description'])->toBe('Shared description');
    });

    it('keeps description optional for existing action callers and rejects duplicates', function (): void {
        $label = app(CreateLabel::class)->handle('existing');
        expect($label->description)->toBeNull();
        $before = remoteLabelSnapshot();

        expect(fn () => app(CreateLabel::class)->handle(' EXISTING ', description: 'Must not replace'))
            ->toThrow(TodoValidationException::class);
        expect(remoteLabelSnapshot())->toBe($before);
    });
});

describe('todo_update_labels', function (): void {
    it('applies an atomic add and remove delta while preserving unrelated labels', function (): void {
        $keep = Label::factory()->for($this->repository, 'repository')->create(['name' => 'keep']);
        $remove = Label::factory()->for($this->repository, 'repository')->create(['name' => 'remove']);
        $add = Label::factory()->for($this->repository, 'repository')->create(['name' => 'add']);
        $this->issue->labels()->attach([$keep->id, $remove->id]);

        RemoteTodoServer::tool(RemoteUpdateLabelsTool::class, [
            'issueId' => $this->issue->id, 'addLabelIds' => [$add->id], 'removeLabelIds' => [$remove->id],
        ])->assertOk()->assertHasNoErrors();

        expect($this->issue->labels()->pluck('labels.id')->sort()->values()->all())->toBe(collect([$keep->id, $add->id])->sort()->values()->all())
            ->and(Label::query()->count())->toBe(3)
            ->and(ChangeLog::query()->where('subject_type', 'issue')->where('subject_id', $this->issue->id)->exists())->toBeTrue();
    });

    it('preserves unrelated unavailable attached labels when applying a valid delta', function (): void {
        $unavailable = Label::factory()->for($this->repository, 'repository')->create(['is_available' => false]);
        $remove = Label::factory()->for($this->repository, 'repository')->create();
        $add = Label::factory()->for($this->repository, 'repository')->create();
        $this->issue->labels()->attach([$unavailable->id, $remove->id]);

        RemoteTodoServer::tool(RemoteUpdateLabelsTool::class, [
            'issueId' => $this->issue->id, 'addLabelIds' => [$add->id], 'removeLabelIds' => [$remove->id],
        ])->assertOk()->assertHasNoErrors();

        expect($this->issue->labels()->pluck('labels.id')->sort()->values()->all())
            ->toBe(collect([$unavailable->id, $add->id])->sort()->values()->all());
    });

    it('preserves unrelated unavailable labels through the shared delta action', function (): void {
        $unavailable = Label::factory()->for($this->repository, 'repository')->create(['is_available' => false]);
        $remove = Label::factory()->for($this->repository, 'repository')->create();
        $add = Label::factory()->for($this->repository, 'repository')->create();
        $this->issue->labels()->attach([$unavailable->id, $remove->id]);

        $updated = app(ChangeRemoteTodoLabels::class)->handle($this->issue->id, [$add->id], [$remove->id]);

        expect($updated->id)->toBe($this->issue->id)
            ->and($updated->labels()->pluck('labels.id')->sort()->values()->all())
            ->toBe(collect([$unavailable->id, $add->id])->sort()->values()->all())
            ->and(GitHubPushQueueItem::query()->where('operation', 'set_issue_labels')->sole()->payload)
            ->toMatchArray(['add_label_ids' => [$add->id], 'remove_label_ids' => [$remove->id]]);
    });

    it('supports add-only and remove-only calls', function (): void {
        $label = Label::factory()->for($this->repository, 'repository')->create();
        RemoteTodoServer::tool(RemoteUpdateLabelsTool::class, ['issueId' => $this->issue->id, 'addLabelIds' => [$label->id]])->assertOk()->assertHasNoErrors();
        expect($this->issue->labels()->pluck('labels.id')->all())->toBe([$label->id]);
        RemoteTodoServer::tool(RemoteUpdateLabelsTool::class, ['issueId' => $this->issue->id, 'removeLabelIds' => [$label->id]])->assertOk()->assertHasNoErrors();
        expect($this->issue->labels()->count())->toBe(0)->and($label->refresh()->exists)->toBeTrue();
    });

    it('refuses missing unavailable temporary and rule issues without any write', function (string $kind): void {
        $label = Label::factory()->for($this->repository, 'repository')->create();
        if ($kind === 'unavailable') {
            $this->issue->update(['is_available' => false]);
        } elseif ($kind === 'temporary') {
            $this->issue->update(['is_temporary' => true]);
        } elseif ($kind === 'rule') {
            $rule = Label::factory()->for($this->repository, 'repository')->create(['name' => 'rule']);
            $this->issue->labels()->attach($rule->id);
        }
        $before = remoteLabelSnapshot();

        RemoteTodoServer::tool(RemoteUpdateLabelsTool::class, [
            'issueId' => $kind === 'missing' ? 999999 : $this->issue->id, 'addLabelIds' => [$label->id],
        ])->assertHasErrors();

        expect(remoteLabelSnapshot())->toBe($before);
    })->with(['missing', 'unavailable', 'temporary', 'rule']);

    it('refuses removing or replacing the rule label itself', function (): void {
        $rule = Label::factory()->for($this->repository, 'repository')->create(['name' => 'rule']);
        $replacement = Label::factory()->for($this->repository, 'repository')->create();
        $this->issue->labels()->attach($rule->id);
        $before = remoteLabelSnapshot();

        RemoteTodoServer::tool(RemoteUpdateLabelsTool::class, ['issueId' => $this->issue->id, 'removeLabelIds' => [$rule->id], 'addLabelIds' => [$replacement->id]])->assertHasErrors();

        expect(remoteLabelSnapshot())->toBe($before);
    });

    it('validates every label before applying any delta', function (string $kind, string $direction): void {
        $keep = Label::factory()->for($this->repository, 'repository')->create();
        $valid = Label::factory()->for($this->repository, 'repository')->create();
        $this->issue->labels()->attach($keep->id);
        $invalidId = match ($kind) {
            'missing' => 999999,
            'unavailable' => Label::factory()->for($this->repository, 'repository')->create(['is_available' => false])->id,
            'cross repository' => Label::factory()->create()->id,
            'rule' => Label::factory()->for($this->repository, 'repository')->create(['name' => 'rule'])->id,
        };
        $arguments = $direction === 'add'
            ? ['addLabelIds' => [$valid->id, $invalidId], 'removeLabelIds' => [$keep->id]]
            : ['addLabelIds' => [$valid->id], 'removeLabelIds' => [$keep->id, $invalidId]];
        $before = remoteLabelSnapshot();

        RemoteTodoServer::tool(RemoteUpdateLabelsTool::class, ['issueId' => $this->issue->id] + $arguments)->assertHasErrors();

        expect(remoteLabelSnapshot())->toBe($before);
    })->with([
        'missing add' => ['missing', 'add'], 'missing remove' => ['missing', 'remove'],
        'unavailable add' => ['unavailable', 'add'], 'unavailable remove' => ['unavailable', 'remove'],
        'foreign add' => ['cross repository', 'add'], 'foreign remove' => ['cross repository', 'remove'],
        'rule add' => ['rule', 'add'],
    ]);

    it('rejects contradictory and empty deltas and malformed IDs', function (array $arguments): void {
        $label = Label::factory()->for($this->repository, 'repository')->create();
        if ($arguments === ['contradiction']) {
            $arguments = ['addLabelIds' => [$label->id], 'removeLabelIds' => [$label->id]];
        }
        $before = remoteLabelSnapshot();

        RemoteTodoServer::tool(RemoteUpdateLabelsTool::class, ['issueId' => $this->issue->id] + $arguments)->assertHasErrors();

        expect(remoteLabelSnapshot())->toBe($before);
    })->with([
        'no delta' => [[]], 'empty lists' => [['addLabelIds' => [], 'removeLabelIds' => []]],
        'contradiction' => [['contradiction']], 'wrong list type' => [['addLabelIds' => '1']],
        'non integer id' => [['addLabelIds' => ['invalid']]], 'zero id' => [['addLabelIds' => [0]]],
    ]);
});

describe('label write rate limit', function (): void {
    it('shares the limit across existing and both label write tools', function (): void {
        config(['dibs-mcp.write_rate_limit' => 2]);
        RemoteTodoServer::tool(SetTodoOwnerTool::class, ['id' => $this->issue->id, 'owner' => 'Andres'])->assertOk()->assertHasNoErrors();
        RemoteTodoServer::tool(RemoteCreateLabelTool::class, ['name' => 'rate label'])->assertOk()->assertHasNoErrors();
        $label = Label::query()->sole();
        $before = remoteLabelSnapshot();

        RemoteTodoServer::tool(RemoteUpdateLabelsTool::class, ['issueId' => $this->issue->id, 'addLabelIds' => [$label->id]])->assertHasErrors(['rate limit']);
        expect(remoteLabelSnapshot())->toBe($before);

        $this->travel(601)->seconds();
        RemoteTodoServer::tool(RemoteUpdateLabelsTool::class, ['issueId' => $this->issue->id, 'addLabelIds' => [$label->id]])->assertOk()->assertHasNoErrors();
        expect($this->issue->labels()->pluck('labels.id')->all())->toBe([$label->id]);
    });
});
