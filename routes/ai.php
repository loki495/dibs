<?php

declare(strict_types=1);

use App\Http\Middleware\AuthenticateRemoteMcp;
use App\Mcp\Servers\RemoteTodoServer;
use App\Mcp\Servers\TodoServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server\Middleware\AddWwwAuthenticateHeader;

Mcp::local('todo', TodoServer::class);

// The remote connector; AuthenticateRemoteMcp answers 404 on every verb while it is disabled (config/dibs-mcp.php).
// It sends its own WWW-Authenticate challenge, which the package's header middleware would overwrite.
Route::middleware(AuthenticateRemoteMcp::class)->group(function (): void {
    Mcp::web('/mcp', RemoteTodoServer::class)->withoutMiddleware(AddWwwAuthenticateHeader::class);
});
