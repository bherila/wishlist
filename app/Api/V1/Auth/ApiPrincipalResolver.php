<?php

declare(strict_types=1);

namespace App\Api\V1\Auth;

use Bherila\McpLaravelBridge\Capabilities\PrincipalResolver;
use Illuminate\Http\Request;

/** The principal {@see AuthenticateApiCaller} attached to the request; anonymous otherwise. */
final class ApiPrincipalResolver implements PrincipalResolver
{
    public const string ATTRIBUTE = 'wishlist_api_principal';

    public function principal(Request $request): ApiPrincipal
    {
        $principal = $request->attributes->get(self::ATTRIBUTE);

        return $principal instanceof ApiPrincipal ? $principal : ApiPrincipal::anonymous();
    }
}
