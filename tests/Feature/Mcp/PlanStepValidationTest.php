<?php

declare(strict_types=1);

use App\Actions\DescribeTodoIssue;
use App\Actions\DescribeWorkOrder;
use App\Actions\ScaffoldTodoPlan as ScaffoldPlan;
use App\Mcp\Servers\TodoServer;
use App\Mcp\Tools\CreateTodoTask;
use App\Mcp\Tools\ReviseTodoTask;
use App\Mcp\Tools\ScaffoldTodoPlan;
use App\Models\GitHubRepository;
use App\Models\Issue;

beforeEach(function (): void {
    GitHubRepository::factory()->create(['owner' => config('github.owner'), 'name' => config('github.repository'), 'full_name' => config('github.owner').'/'.config('github.repository')]);
});

it('warns on incomplete plan children on create and revise while accepting fields and body lines', function (): void {
    $plan = app(ScaffoldPlan::class)->handle(title: 'Plan', newLabelName: 'plan');
    TodoServer::tool(CreateTodoTask::class, ['title' => 'Incomplete', 'parentId' => $plan->id])
        ->assertOk()->assertSee('warnings')->assertSee('Done-when')->assertSee('Evidence')->assertSee('Files likely');
    $child = Issue::query()->where('title', 'Incomplete')->sole();
    TodoServer::tool(ReviseTodoTask::class, ['id' => $child->id, 'expectedRevision' => $child->revision, 'body' => 'Evidence: tests'])
        ->assertOk()->assertSee('warnings')->assertSee('Done-when')->assertSee('Files likely');
    $child->refresh();
    TodoServer::tool(ReviseTodoTask::class, ['id' => $child->id, 'expectedRevision' => $child->revision, 'step' => ['doneWhen' => 'Done', 'filesLikely' => 'app/']])
        ->assertOk()->assertDontSee('warnings');
});

it('stores model and effort and includes them in the detail and work order', function (): void {
    $plan = app(ScaffoldPlan::class)->handle(title: 'Plan', children: [['title' => 'Step', 'step' => ['model' => 'example-model', 'effort' => 'high']]]);
    $child = $plan->children->sole()->fresh();
    $detail = app(DescribeTodoIssue::class)->handle($child->id);
    $order = app(DescribeWorkOrder::class)->handle($child);
    expect($detail['step']['model'])->toBe('example-model')->and($detail['step']['effort'])->toBe('high')
        ->and($order['model'])->toBe('example-model')->and($order['effort'])->toBe('high');
});

it('warns at 80 available children and suggests a themed sub-parent', function (): void {
    $plan = app(ScaffoldPlan::class)->handle(title: 'Plan', newLabelName: 'plan');
    Issue::factory()->count(79)->create(['parent_issue_id' => $plan->id]);
    TodoServer::tool(CreateTodoTask::class, ['title' => 'Eightieth', 'parentId' => $plan->id])
        ->assertOk()->assertSee('80')->assertSee('themed sub-parent');
});

it('returns scaffold lint and accepts model and effort through the tool', function (): void {
    TodoServer::tool(ScaffoldTodoPlan::class, ['title' => 'Plan', 'children' => [
        ['title' => 'Step', 'step' => ['model' => 'model-a', 'effort' => 'high']],
    ]])->assertOk()->assertSee('stepLint')->assertSee('Done-when');
    $child = Issue::query()->where('title', 'Step')->sole();
    expect(app(DescribeTodoIssue::class)->handle($child->id)['step']['model'])->toBe('model-a');
    TodoServer::tool(ReviseTodoTask::class, ['id' => $child->id, 'expectedRevision' => $child->revision, 'step' => ['model' => null, 'effort' => 'low']])->assertOk();
    expect($child->fresh()->step_model)->toBeNull()->and($child->fresh()->step_effort)->toBe('low');
});

it('does not warn about contract fields for an ordinary parent', function (): void {
    $parent = Issue::factory()->create();
    TodoServer::tool(CreateTodoTask::class, ['title' => 'Child', 'parentId' => $parent->id])->assertOk()->assertDontSee('warnings');
});
