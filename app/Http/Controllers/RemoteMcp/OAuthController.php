<?php

declare(strict_types=1);

namespace App\Http\Controllers\RemoteMcp;

use App\Http\Controllers\Controller;
use App\Services\RemoteMcp\OAuthServer;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Discovery, registration, authorization and token endpoints of the remote MCP connector. Routed
 * without the web middleware group (routes/mcp.php): no session, cookies or CSRF token, since
 * OAuth clients carry none; the approval form is protected by its Origin check instead.
 */
class OAuthController extends Controller
{
    public function __construct(private readonly OAuthServer $server) {}

    public function protectedResource(): Response
    {
        return $this->respond(fn (): array => $this->server->protectedResourceMetadata());
    }

    public function authorizationServer(): Response
    {
        return $this->respond(fn (): array => $this->server->authorizationServerMetadata());
    }

    public function register(Request $request): Response
    {
        return $this->respond(fn (): array => $this->server->register($request->getContent(), $request->header('Content-Type')));
    }

    public function authorizeForm(Request $request): Response
    {
        return $this->respond(fn (): array => $this->server->authorizeForm($request->query()));
    }

    public function authorizeSubmit(Request $request): Response
    {
        return $this->respond(fn (): array => $this->server->authorizeSubmit($request->post(), $request->header('Origin')));
    }

    public function token(Request $request): Response
    {
        return $this->respond(fn (): array => $this->server->token($request->post(), $request->header('Content-Type')));
    }

    /** @param Closure(): array<string, mixed> $action */
    private function respond(Closure $action): Response
    {
        try {
            $result = $action();
        } catch (Throwable $e) {
            if (config('app.debug') === true) {
                throw $e;
            }
            report($e);
            $result = ['_http' => 503, 'error' => 'temporarily_unavailable'];
        }

        $status = is_int($result['_http'] ?? null) ? $result['_http'] : 200;
        $headers = ['Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff'];
        if (is_array($result['_headers'] ?? null)) {
            $headers = array_merge($headers, $result['_headers']);
        }

        if (is_string($result['_location'] ?? null)) {
            return new RedirectResponse($result['_location'], $status, $headers);
        }
        if (is_array($result['_view'] ?? null)) {
            return new HttpResponse(view('mcp.authorize', $result['_view'])->render(), $status, $headers + ['Content-Type' => 'text/html; charset=utf-8']);
        }

        unset($result['_http'], $result['_headers'], $result['_location'], $result['_view']);

        return new JsonResponse($result, $status, $headers, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
