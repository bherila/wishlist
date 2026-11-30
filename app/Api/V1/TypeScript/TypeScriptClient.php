<?php

declare(strict_types=1);

namespace App\Api\V1\TypeScript;

use Bherila\McpLaravelBridge\Capabilities\Operation;
use LogicException;

/**
 * A typed client for the REST operations the caller can use, with no stored
 * credentials: each operation becomes a method whose input and output are the types
 * its schemas declare. Path parameters are taken from the input by name.
 */
final class TypeScriptClient
{
    /** @param list<Operation> $operations */
    public static function render(array $operations): string
    {
        $declarations = [];
        $routes = [];
        $methods = [];
        foreach ($operations as $operation) {
            if ($operation->rest === null) {
                continue;
            }
            if (! is_array($operation->input) || ($operation->output !== null && ! is_array($operation->output))) {
                throw new LogicException('The client requires inline operation schemas.');
            }
            $name = json_encode($operation->id, JSON_THROW_ON_ERROR);
            $declarations[] = self::indent(TypeScriptSignature::declaration($operation->id, $operation->description, $operation->input, $operation->output));
            $routes[$operation->id] = [
                'method' => strtoupper($operation->rest->method),
                'path' => $operation->rest->path,
                'params' => $operation->rest->pathParameters,
            ];
            $properties = (array) ($operation->input['properties'] ?? []);
            $methods[] = '    '.$name.': ('.($properties === [] ? '' : 'input').') => request<Awaited<ReturnType<WishlistClient['.$name.']>>>('.$name.($properties === [] ? '' : ', input').'),';
        }
        $routeJson = json_encode($routes, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return "// Generated from the Wishlist operation registry for this credential.\n\n"
            ."export interface WishlistClient {\n".implode("\n", $declarations)."\n}\n\n"
            .'const routes: Record<string, { method: string; path: string; params: string[] }> = '.$routeJson.";\n\n"
            .self::runtime()."\n".implode("\n", $methods)."\n  };\n}\n";
    }

    private static function indent(string $declaration): string
    {
        return implode("\n", array_map(static fn (string $line): string => $line === '' ? '' : '  '.$line, explode("\n", $declaration)));
    }

    private static function runtime(): string
    {
        return <<<'TS'
export class WishlistApiError extends Error {
  constructor(message: string, public readonly status: number) {
    super(message);
    this.name = "WishlistApiError";
  }
}

/** baseUrl is the REST resource URL, including /api/v1. */
export function createWishlistClient(options: {
  baseUrl: string;
  token: string;
  fetch?: typeof globalThis.fetch;
}): WishlistClient {
  const send = options.fetch ?? globalThis.fetch;
  async function request<T>(name: string, input: Record<string, unknown> = {}): Promise<T> {
    const route = routes[name];
    const rest: Record<string, unknown> = { ...input };
    let path = route.path;
    for (const param of route.params) {
      path = path.replace("{" + param + "}", encodeURIComponent(String(rest[param] ?? "")));
      delete rest[param];
    }
    const url = new URL(options.baseUrl.replace(/\/+$/, "") + path);
    const init: RequestInit = {
      method: route.method,
      headers: { Authorization: "Bearer " + options.token, Accept: "application/json" },
    };
    if (route.method === "GET" || route.method === "DELETE") {
      for (const [key, value] of Object.entries(rest)) {
        if (value !== undefined && value !== null) url.searchParams.set(key, String(value));
      }
    } else {
      init.headers = { ...init.headers, "Content-Type": "application/json" };
      init.body = JSON.stringify(rest);
    }
    const response = await send(url.toString(), init);
    let payload: unknown;
    try { payload = await response.json(); }
    catch { throw new WishlistApiError(response.statusText || "Invalid API response", response.status); }
    if (!response.ok) {
      const message = payload !== null && typeof payload === "object" && typeof (payload as { message?: unknown }).message === "string"
        ? (payload as { message: string }).message
        : response.statusText || "API request failed";
      throw new WishlistApiError(message, response.status);
    }
    return payload as T;
  }
  return {
TS;
    }
}
