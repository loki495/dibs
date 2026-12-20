<?php

declare(strict_types=1);

namespace App\Mcp\Servers;

use App\Mcp\Methods\InitializeLegacyClient;
use App\Mcp\Methods\LogToolCall;
use App\Mcp\Tools\DescribeTodoServer;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

/**
 * The remote (HTTPS) MCP server behind AuthenticateRemoteMcp at /mcp. It lists only the tools that are
 * safe without a host process: claims bind to a local PID, so no claim lifecycle tool is offered here.
 */
#[Name('Dibs')]
#[Version('0.1.0')]
#[Instructions('Remote connector for this Dibs workspace. Call todo_status first to confirm the server and repository identity.')]
class RemoteTodoServer extends Server
{
    protected array $tools = [
        DescribeTodoServer::class,
    ];

    protected function boot(): void
    {
        $this->addMethod('initialize', InitializeLegacyClient::class);
        $this->addMethod('tools/call', LogToolCall::class);
    }
}
