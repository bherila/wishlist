<?php

declare(strict_types=1);

namespace App\Api\V1\Auth;

use Closure;

/**
 * An MCP tool's in-process call into its REST operation. While one runs, the nested
 * request acts as the MCP caller ({@see AuthenticateApiCaller}) with the MCP token's
 * scopes, instead of re-authenticating a token bound to the MCP resource against REST.
 *
 * Held in the container (scoped to the outer request), never in the request, so no
 * client can claim it.
 */
final class InternalApiDispatch
{
    private ?ApiPrincipal $principal = null;

    /**
     * @template T
     *
     * @param  Closure(): T  $dispatch
     * @return T
     */
    public function as(ApiPrincipal $principal, Closure $dispatch): mixed
    {
        $previous = $this->principal;
        $this->principal = $principal;
        try {
            return $dispatch();
        } finally {
            $this->principal = $previous;
        }
    }

    public function principal(): ?ApiPrincipal
    {
        return $this->principal;
    }
}
