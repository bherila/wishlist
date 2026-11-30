<?php

namespace Tests\Feature\Api;

use App\Api\V1\Http\AuthenticateApiCaller;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route as RouteFacade;
use Tests\TestCase;

/**
 * The `api` limiter keys on the signed-in user (RateLimits::actor reads $request->user()),
 * which AuthenticateApiCaller supplies. The router sorts priority-listed middleware first, so
 * unless the caller middleware is listed ahead of ThrottleRequests, every limiter runs before
 * anyone is identified and all callers behind one address share a single bucket.
 */
class ApiThrottleKeyTest extends TestCase
{
    public function test_every_api_route_identifies_the_caller_before_any_throttle(): void
    {
        $routes = array_filter(
            RouteFacade::getRoutes()->getRoutes(),
            static fn (Route $route): bool => in_array(AuthenticateApiCaller::class, $route->gatherMiddleware(), true),
        );
        $this->assertNotEmpty($routes);

        $router = $this->app->make(Router::class);
        foreach ($routes as $route) {
            $order = array_map(
                static fn ($middleware): string => is_string($middleware) ? $middleware : 'closure',
                $router->gatherRouteMiddleware($route),
            );
            $caller = array_search(AuthenticateApiCaller::class, $order, true);
            foreach ($order as $position => $middleware) {
                if ($middleware === ThrottleRequests::class || str_starts_with($middleware, 'throttle:') || str_starts_with($middleware, ThrottleRequests::class.':')) {
                    $this->assertGreaterThan($caller, $position, $route->getName().': '.$middleware.' runs before AuthenticateApiCaller');
                }
            }
        }
    }
}
