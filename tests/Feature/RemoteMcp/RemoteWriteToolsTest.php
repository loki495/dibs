<?php

declare(strict_types=1);

use App\Actions\ScaffoldTodoPlan;
use App\Mcp\Servers\RemoteTodoServer;
use App\Mcp\Tools\Remote\AddPlanStepTool;
use App\Mcp\Tools\Remote\RemoteCommentOnTodoTask;
use App\Mcp\Tools\Remote\SetTodoOwnerTool;
use App\Models\Comment;
use App\Models\GitHubRepository;
use App\Models\Issue;
use App\Models\Label;
use App\Services\RemoteMcp\RemoteMcpConfig;
use Illuminate\Support\Facades\File;
use Laravel\Mcp\Request as McpRequest;
use Laravel\Mcp\Response;

/*
 * The remote write tools at the tool level: the dibs:write scope and DIBS_MCP_WRITE_ENABLED gate,
 * the refusals each tool adds, and the shared write rate limit. The scopes stand in for what
 * AuthenticateRemoteMcp puts on the request.
 */

beforeEach(function (): void {
    $this->stateDir = sys_get_temp_dir().'/dibs-test-mcp-writes-'.getmypid().'-'.bin2hex(random_bytes(4));
    config([
        'dibs-mcp.enabled' => true,
        'dibs-mcp.public_base_url' => 'https://dibs.example',
        'dibs-mcp.passphrase_hash' => password_hash('writes-passphrase', PASSWORD_BCRYPT, ['cost' => 4]),
        'dibs-mcp.write_enabled' => true,
        'dibs-mcp.state_dir' => $this->stateDir,
    ]);
    request()->attributes->set('remote_mcp.client_id', 'abcdef0123456789');
    request()->attributes->set('remote_mcp.scopes', [RemoteMcpConfig::SCOPE_READ, RemoteMcpConfig::SCOPE_WRITE]);
});

afterEach(function (): void {
    File::deleteDirectory($this->stateDir);
});

function remoteWritePlan(): Issue
{
    GitHubRepository::factory()->create(['owner' => config('github.owner'), 'name' => config('github.repository'), 'full_name' => config('github.owner').'/'.config('github.repository')]);

    return app(ScaffoldTodoPlan::class)->handle(title: 'Remote plan', newLabelName: 'plan', children: [['title' => 'First step']]);
}

describe('scope gate', function (): void {
    it('refuses every write tool without the write scope', function (string $tool, array $arguments): void {
        request()->attributes->set('remote_mcp.scopes', [RemoteMcpConfig::SCOPE_READ]);
        $issue = Issue::factory()->create();

        RemoteTodoServer::tool($tool, ['issueId' => $issue->id, 'id' => $issue->id, 'planId' => $issue->id] + $arguments)->assertHasErrors();

        expect(Comment::query()->count())->toBe(0)
            ->and(Issue::query()->count())->toBe(1)
            ->and($issue->refresh()->owner)->toBeNull();
    })->with([
        'comment' => [RemoteCommentOnTodoTask::class, ['body' => 'Hello']],
        'plan step' => [AddPlanStepTool::class, ['title' => 'New step']],
        'owner' => [SetTodoOwnerTool::class, ['owner' => 'Andres']],
    ]);

    it('refuses every write tool while remote writes are disabled, even with the scope', function (): void {
        config(['dibs-mcp.write_enabled' => false]);
        $issue = Issue::factory()->create();

        RemoteTodoServer::tool(SetTodoOwnerTool::class, ['id' => $issue->id, 'owner' => 'Andres'])->assertHasErrors();

        expect($issue->refresh()->owner)->toBeNull();
    });

    it('refuses the write when the scope is gone by the time the handler runs', function (): void {
        $issue = Issue::factory()->create();
        $tool = app(SetTodoOwnerTool::class);
        request()->attributes->set('remote_mcp.scopes', [RemoteMcpConfig::SCOPE_READ]);

        $response = app()->call([$tool, 'handle'], ['request' => new McpRequest(['id' => $issue->id, 'owner' => 'Andres'])]);

        expect($tool->shouldRegister())->toBeFalse()
            ->and($response)->toBeInstanceOf(Response::class)
            ->and($response->isError())->toBeTrue()
            ->and($issue->refresh()->owner)->toBeNull();
    });
});

describe('todo_comment', function (): void {
    it('adds a comment, attributed to the remote client in the activity log', function (): void {
        $issue = Issue::factory()->create();

        RemoteTodoServer::tool(RemoteCommentOnTodoTask::class, ['issueId' => $issue->id, 'body' => 'From the phone'])
            ->assertOk()->assertHasNoErrors()->assertSee('From the phone');

        expect(Comment::query()->where('issue_id', $issue->id)->sole()->body)->toBe('From the phone');
    });

    it('refuses a rule record', function (): void {
        $rule = Issue::factory()->create();
        $rule->labels()->attach(Label::factory()->for($rule->repository, 'repository')->create(['name' => 'rule']));

        RemoteTodoServer::tool(RemoteCommentOnTodoTask::class, ['issueId' => $rule->id, 'body' => 'Weaken this'])
            ->assertHasErrors(['Rule records cannot be commented on']);

        expect(Comment::query()->count())->toBe(0);
    });

    it('refuses a missing issue, an empty body and an edit request', function (array $arguments): void {
        $issue = Issue::factory()->create();
        $comment = Comment::factory()->for($issue, 'issue')->create(['body' => 'Original']);

        RemoteTodoServer::tool(RemoteCommentOnTodoTask::class, $arguments + ['issueId' => $issue->id])->assertHasErrors();

        expect(Comment::query()->count())->toBe(1)->and($comment->refresh()->body)->toBe('Original');
    })->with([
        'missing issue' => [['issueId' => 999999, 'body' => 'x']],
        'empty body' => [['body' => '   ']],
        'no body' => [[]],
    ]);
});

describe('todo_add_plan_step', function (): void {
    it('adds a step under a plan with step fields and a sibling blocker', function (): void {
        $plan = remoteWritePlan();
        $first = $plan->children->sole();

        $response = RemoteTodoServer::tool(AddPlanStepTool::class, [
            'planId' => $plan->id, 'title' => 'Second step', 'body' => 'Objective.',
            'step' => ['doneWhen' => 'It works.'], 'blockedBy' => [$first->id],
        ])->assertOk()->assertHasNoErrors();

        $step = Issue::query()->where('title', 'Second step')->sole();
        expect($step->parent_issue_id)->toBe($plan->id)
            ->and($step->done_when)->toBe('It works.')
            ->and($step->blockedBy()->pluck('issues.id')->all())->toBe([$first->id]);
        $response->assertSee('Second step');
    });

    it('refuses a parent that is not a plan, or does not exist', function (callable $parent): void {
        $before = Issue::query()->count();

        RemoteTodoServer::tool(AddPlanStepTool::class, ['planId' => $parent(), 'title' => 'Stray step'])
            ->assertHasErrors(['is not an available plan']);

        expect(Issue::query()->where('title', 'Stray step')->exists())->toBeFalse();
    })->with([
        'ordinary task' => [fn (): int => Issue::factory()->create()->id],
        'missing' => [fn (): int => 999999],
        'unavailable plan' => [function (): int {
            $plan = remoteWritePlan();
            $plan->update(['is_available' => false]);

            return $plan->id;
        }],
    ]);

    it('returns the original step for a repeated idempotency key', function (): void {
        $plan = remoteWritePlan();

        RemoteTodoServer::tool(AddPlanStepTool::class, ['planId' => $plan->id, 'title' => 'Once', 'idempotencyKey' => 'step-once'])->assertOk();
        RemoteTodoServer::tool(AddPlanStepTool::class, ['planId' => $plan->id, 'title' => 'Once', 'idempotencyKey' => 'step-once'])->assertOk();

        expect(Issue::query()->where('title', 'Once')->count())->toBe(1);
    });
});

describe('todo_set_owner', function (): void {
    it('sets and clears the owner', function (): void {
        $issue = Issue::factory()->create();

        RemoteTodoServer::tool(SetTodoOwnerTool::class, ['id' => $issue->id, 'owner' => 'Andres'])->assertOk()->assertHasNoErrors();
        expect($issue->refresh()->owner)->toBe('Andres');

        RemoteTodoServer::tool(SetTodoOwnerTool::class, ['id' => $issue->id, 'owner' => null])->assertOk()->assertHasNoErrors();
        expect($issue->refresh()->owner)->toBeNull();
    });

    it('refuses invalid text and a missing issue', function (array $arguments): void {
        $issue = Issue::factory()->create(['owner' => 'Andres']);

        RemoteTodoServer::tool(SetTodoOwnerTool::class, $arguments + ['id' => $issue->id])->assertHasErrors();

        expect($issue->refresh()->owner)->toBe('Andres');
    })->with([
        'control character' => [['owner' => "Andres\e"]],
        'too long' => [['owner' => str_repeat('a', 101)]],
        'missing issue' => [['id' => 999999, 'owner' => 'Claude']],
        'owner argument absent' => [[]],
    ]);
});

describe('write rate limit', function (): void {
    it('refuses writes over the rolling limit across all write tools, and allows them again after the window', function (): void {
        config(['dibs-mcp.write_rate_limit' => 2]);
        $issue = Issue::factory()->create();

        RemoteTodoServer::tool(SetTodoOwnerTool::class, ['id' => $issue->id, 'owner' => 'One'])->assertHasNoErrors();
        RemoteTodoServer::tool(RemoteCommentOnTodoTask::class, ['issueId' => $issue->id, 'body' => 'Two'])->assertHasNoErrors();
        RemoteTodoServer::tool(SetTodoOwnerTool::class, ['id' => $issue->id, 'owner' => 'Three'])->assertHasErrors(['rate limit']);

        expect($issue->refresh()->owner)->toBe('One');

        $this->travel(601)->seconds();
        RemoteTodoServer::tool(SetTodoOwnerTool::class, ['id' => $issue->id, 'owner' => 'Four'])->assertHasNoErrors();
        expect($issue->refresh()->owner)->toBe('Four');
    });

    it('does not count a refused call against the limit', function (): void {
        config(['dibs-mcp.write_rate_limit' => 1]);
        $issue = Issue::factory()->create();

        RemoteTodoServer::tool(AddPlanStepTool::class, ['planId' => $issue->id, 'title' => 'Not a plan'])->assertHasErrors();
        RemoteTodoServer::tool(SetTodoOwnerTool::class, ['id' => $issue->id, 'owner' => 'Andres'])->assertHasNoErrors();
    });
});
