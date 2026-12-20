<?php

declare(strict_types=1);

use App\Http\Controllers\RemoteMcp\OAuthController;
use Illuminate\Support\Facades\Route;

/*
 * The remote MCP connector's OAuth endpoints, loaded by bootstrap/app.php outside the web middleware
 * group. Each answers 404 while the connector is disabled (config/dibs-mcp.php).
 */
Route::get('/.well-known/oauth-protected-resource', [OAuthController::class, 'protectedResource']);
Route::get('/.well-known/oauth-protected-resource/mcp', [OAuthController::class, 'protectedResource']);
Route::get('/.well-known/oauth-authorization-server', [OAuthController::class, 'authorizationServer']);

Route::middleware('remote-mcp.ip:oauth')->group(function (): void {
    Route::post('/oauth/register', [OAuthController::class, 'register'])->middleware('remote-mcp.ip:register');
    Route::get('/oauth/authorize', [OAuthController::class, 'authorizeForm']);
    Route::post('/oauth/authorize', [OAuthController::class, 'authorizeSubmit']);
    Route::post('/oauth/token', [OAuthController::class, 'token']);
});
