<?php

declare(strict_types=1);

namespace App\Mcp\Servers;

use App\Mcp\Methods\InitializeLegacyClient;
use App\Mcp\Methods\LogToolCall;
use App\Mcp\Tools\DescribeTodoClaimTool;
use App\Mcp\Tools\DescribeTodoContext;
use App\Mcp\Tools\DescribeTodoIssue;
use App\Mcp\Tools\DescribeTodoMetadata;
use App\Mcp\Tools\DescribeTodoQueueStatus;
use App\Mcp\Tools\DescribeTodoServer;
use App\Mcp\Tools\FindDroppedWorkTool;
use App\Mcp\Tools\ListTodoTasks;
use App\Mcp\Tools\NextTodoStep;
use App\Mcp\Tools\PeekTodoTasks;
use App\Mcp\Tools\Remote\AddPlanStepTool;
use App\Mcp\Tools\Remote\RemoteCloseTodoTool;
use App\Mcp\Tools\Remote\RemoteCommentOnTodoTask;
use App\Mcp\Tools\Remote\RemoteCreateLabelTool;
use App\Mcp\Tools\Remote\RemoteCreateTodoTask;
use App\Mcp\Tools\Remote\RemoteReleaseTodoClaimTool;
use App\Mcp\Tools\Remote\RemoteReopenTodoTool;
use App\Mcp\Tools\Remote\RemoteUpdateLabelsTool;
use App\Mcp\Tools\Remote\SetTodoOwnerTool;
use App\Mcp\Tools\SearchTodoIssues;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

/**
 * The remote (HTTPS) MCP server behind AuthenticateRemoteMcp at /mcp. It lists only the tools that are
 * safe without a host process: claims bind to a local PID, so no claim lifecycle tool is offered here.
 * The write tools are listed and callable only while remote writes are enabled and the token
 * holds dibs:write (RemoteWriteGate).
 */
#[Name('Dibs')]
#[Version('0.1.0')]
#[Instructions('Remote connector for this Dibs workspace. Call todo_status first to confirm the server and repository identity.')]
class RemoteTodoServer extends Server
{
    protected array $tools = [
        DescribeTodoServer::class,
        DescribeTodoContext::class,
        DescribeTodoMetadata::class,
        ListTodoTasks::class,
        SearchTodoIssues::class,
        DescribeTodoIssue::class,
        PeekTodoTasks::class,
        DescribeTodoQueueStatus::class,
        NextTodoStep::class,
        DescribeTodoClaimTool::class,
        FindDroppedWorkTool::class,
        RemoteCommentOnTodoTask::class,
        RemoteCreateTodoTask::class,
        RemoteCreateLabelTool::class,
        RemoteUpdateLabelsTool::class,
        RemoteCloseTodoTool::class,
        RemoteReopenTodoTool::class,
        RemoteReleaseTodoClaimTool::class,
        AddPlanStepTool::class,
        SetTodoOwnerTool::class,
    ];

    protected function boot(): void
    {
        $this->addMethod('initialize', InitializeLegacyClient::class);
        $this->addMethod('tools/call', LogToolCall::class);
    }
}
