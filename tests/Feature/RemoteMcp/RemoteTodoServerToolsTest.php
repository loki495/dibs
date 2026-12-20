<?php

declare(strict_types=1);

use App\Mcp\Servers\RemoteTodoServer;
use App\Mcp\Servers\TodoServer;
use App\Mcp\Tools\CreateTodoTask;
use App\Mcp\Tools\DescribeTodoServer;
use App\Mcp\Tools\Remote\RemoteCloseTodoTool;
use App\Mcp\Tools\Remote\RemoteCreateLabelTool;
use App\Mcp\Tools\Remote\RemoteCreateTodoTask;
use App\Mcp\Tools\Remote\RemoteReleaseTodoClaimTool;
use App\Mcp\Tools\Remote\RemoteReopenTodoTool;
use App\Mcp\Tools\Remote\RemoteUpdateLabelsTool;

/*
 * Pins the remote tool list: adding or removing a tool here is a deliberate, reviewed change.
 */

function remoteToolNames(string $server): array
{
    $property = new ReflectionProperty($server, 'tools');
    $names = array_map(fn (string $class): string => (new $class)->name(), $property->getDefaultValue());
    sort($names);

    return $names;
}

it('lists exactly the 11 read tools and the 9 scope-gated write tools', function (): void {
    expect(remoteToolNames(RemoteTodoServer::class))->toBe([
        'todo_add_plan_step',
        'todo_claim_status',
        'todo_close',
        'todo_comment',
        'todo_context',
        'todo_create',
        'todo_create_label',
        'todo_dropped',
        'todo_list',
        'todo_metadata',
        'todo_next',
        'todo_peek',
        'todo_queue_status',
        'todo_release_claim',
        'todo_reopen',
        'todo_search',
        'todo_set_owner',
        'todo_show',
        'todo_status',
        'todo_update_labels',
    ]);
});

it('offers no other write, claim or report tool', function (): void {
    $remote = remoteToolNames(RemoteTodoServer::class);

    foreach (['todo_scaffold_plan', 'todo_revise', 'todo_claim', 'todo_heartbeat', 'todo_release', 'todo_complete', 'todo_report_bug'] as $excluded) {
        expect($remote)->not->toContain($excluded);
    }
});

it('adds only the remote-only close and release claim tools and the four other remote-only write tools to the local server tools', function (): void {
    expect(array_values(array_diff(remoteToolNames(RemoteTodoServer::class), remoteToolNames(TodoServer::class))))->toBe(['todo_add_plan_step', 'todo_close', 'todo_create_label', 'todo_release_claim', 'todo_set_owner', 'todo_update_labels']);
});

it('registers the bounded remote create class and excludes the local create class', function (): void {
    $tools = (new ReflectionProperty(RemoteTodoServer::class, 'tools'))->getDefaultValue();

    expect($tools)->toContain(RemoteCreateTodoTask::class, RemoteCreateLabelTool::class, RemoteUpdateLabelsTool::class, RemoteCloseTodoTool::class, RemoteReopenTodoTool::class, RemoteReleaseTodoClaimTool::class)->not->toContain(CreateTodoTask::class);
});

it('answers a read tool through the remote server', function (): void {
    RemoteTodoServer::tool(DescribeTodoServer::class)->assertOk();
});

it('rejects a tool the remote server does not list', function (): void {
    RemoteTodoServer::tool(CreateTodoTask::class, ['title' => 'x'])->assertHasErrors();
});
