<?php

declare(strict_types=1);

use App\Mcp\Servers\RemoteTodoServer;
use App\Mcp\Servers\TodoServer;
use App\Mcp\Tools\CreateTodoTask;
use App\Mcp\Tools\DescribeTodoServer;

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

it('lists exactly the 11 read tools', function (): void {
    expect(remoteToolNames(RemoteTodoServer::class))->toBe([
        'todo_claim_status',
        'todo_context',
        'todo_dropped',
        'todo_list',
        'todo_metadata',
        'todo_next',
        'todo_peek',
        'todo_queue_status',
        'todo_search',
        'todo_show',
        'todo_status',
    ]);
});

it('offers no write, claim or report tool', function (): void {
    $remote = remoteToolNames(RemoteTodoServer::class);

    foreach (['todo_create', 'todo_scaffold_plan', 'todo_revise', 'todo_comment', 'todo_claim', 'todo_heartbeat', 'todo_release', 'todo_complete', 'todo_reopen', 'todo_report_bug'] as $excluded) {
        expect($remote)->not->toContain($excluded);
    }
});

it('is a subset of the local server tools', function (): void {
    expect(array_diff(remoteToolNames(RemoteTodoServer::class), remoteToolNames(TodoServer::class)))->toBe([]);
});

it('answers a read tool through the remote server', function (): void {
    RemoteTodoServer::tool(DescribeTodoServer::class)->assertOk();
});

it('rejects a tool the remote server does not list', function (): void {
    RemoteTodoServer::tool(CreateTodoTask::class, ['title' => 'x'])->assertHasErrors();
});
