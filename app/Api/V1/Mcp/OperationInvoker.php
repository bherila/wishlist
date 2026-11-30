<?php

declare(strict_types=1);

namespace App\Api\V1\Mcp;

use App\Api\V1\Auth\ApiPrincipal;
use App\Api\V1\Auth\InternalApiDispatch;
use Bherila\McpLaravelBridge\Capabilities\Operation;
use Bherila\McpLaravelBridge\Http\InternalAgentApiTransport;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use LogicException;

/**
 * An MCP tool's way into its REST operation. The method and path come from the
 * operation's REST binding, so a tool cannot reach any route its operation does not
 * document; the route then does all of the work (GateOperation, validation, ListViewer,
 * the domain Action) exactly as for a REST client.
 */
final class OperationInvoker
{
    public function __construct(
        private readonly Router $router,
        private readonly ExceptionHandler $exceptions,
        private readonly Application $application,
        private readonly InternalApiDispatch $dispatch,
    ) {}

    /**
     * @param  array<string, mixed>  $arguments  the tool's arguments: path parameters by name, then the rest
     * @return array{status: int, json: array<string, mixed>|null}
     */
    public function call(Request $outer, ApiPrincipal $principal, Operation $operation, array $arguments): array
    {
        $rest = $operation->rest ?? throw new LogicException("Operation [{$operation->id}] has no REST binding.");
        $path = $rest->path;
        foreach ($rest->pathParameters as $name) {
            $value = $arguments[$name] ?? null;
            if (! is_string($value) && ! is_int($value)) {
                return ['status' => 422, 'json' => ['message' => "The {$name} argument is required."]];
            }
            $path = str_replace('{'.$name.'}', rawurlencode((string) $value), $path);
            unset($arguments[$name]);
        }

        $method = strtoupper($rest->method);
        $read = in_array($method, ['GET', 'HEAD', 'DELETE'], true);
        $transport = new InternalAgentApiTransport($this->router, $this->exceptions, $outer, $this->application);
        $response = $this->dispatch->as($principal, fn () => $transport->send(
            $method,
            ltrim($path, '/'),
            query: $read ? array_filter($arguments, static fn (mixed $value): bool => is_scalar($value)) : [],
            json: $read ? null : $arguments,
        ));

        return ['status' => $response->status, 'json' => $response->json];
    }
}
