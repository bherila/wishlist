<?php

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
*/

use App\Api\V1\Http\AuthenticateApiCaller;
use App\Api\V1\Http\McpController;
use App\Api\V1\Http\OpenApiController;
use App\Api\V1\Http\TypeScriptClientController;
use App\Api\V1\Operations;
use App\Api\V1\Scopes;
use App\Http\Controllers\BrevoInboundWebhookController;
use App\Http\Middleware\VerifyBrevoInboundToken;
use Bherila\McpLaravelBridge\Http\McpHttpSecurityMiddleware;
use BWH\Auth\Http\Middleware\ExpectOAuthResource;
use Illuminate\Support\Facades\Route;
use Laravel\Passport\Http\Middleware\CheckToken;

// The REST contract, generated from the operation registry. Public: it describes, never serves, data.
Route::get('/openapi.json', OpenApiController::class)->middleware('throttle:openapi')->name('api.openapi');

// /api/v1: one route per registry operation (App\Api\V1\Operations), for the website's
// session (CSRF-checked) and for REST-bound OAuth tokens alike. GateOperation, added by
// Route::operation(), checks each operation's scopes.
Route::prefix('v1')
    ->name(Operations::ROUTE_PREFIX)
    ->middleware([AuthenticateApiCaller::class, 'throttle:api'])
    ->group(static function (): void {
        foreach (Operations::definitions() as $operation) {
            $route = Route::operation($operation->id, Operations::action($operation));
            $limiter = Operations::limiter($operation);
            if ($limiter !== null) {
                $route->middleware('throttle:'.$limiter);
            }
        }

        Route::get('/client.ts', TypeScriptClientController::class)->name('client');
    });

// The MCP endpoint: its own protected resource, so a REST token cannot open it. The
// bridge's Origin/Host/size edge is outermost, then the resource binding, the token, the
// connection scope and a throttle. The bridge's edge refuses every JSON-RPC batch, so the
// throttle counts messages.
Route::options('/v1/mcp', static fn () => response()->noContent())
    ->middleware(McpHttpSecurityMiddleware::class)
    ->name('api.v1.mcp.preflight');
Route::match(['POST', 'DELETE'], '/v1/mcp', McpController::class)
    ->middleware([
        McpHttpSecurityMiddleware::class,
        ExpectOAuthResource::class.':mcp',
        'auth:api',
        CheckToken::using(Scopes::MCP_USE),
        'throttle:mcp',
    ])
    ->name('api.v1.mcp');

// Reply-by-email through Brevo's inbound parsing (docs/MAIL.md, "Brevo inbound parsing").
// 404 until MAIL_INBOUND_BREVO_TOKEN is set; the token is checked before the body is validated.
Route::post('/inbound-mail/brevo', BrevoInboundWebhookController::class)
    ->middleware(['throttle:inbound-mail-brevo', VerifyBrevoInboundToken::class])
    ->name('inbound-mail.brevo');
