<?php

declare(strict_types=1);

namespace App\Api\V1\Auth;

use App\Models\User;
use App\Support\ProviderAdministration;
use Bherila\McpLaravelBridge\Capabilities\AuthenticatedPrincipal;

/**
 * The caller of one /api/v1 or MCP request: who they are, how they authenticated and the
 * scopes they carry. The website's session carries every REST scope; an OAuth token
 * carries the scopes it was granted. Authorization on any one list is never decided
 * here: that is ListViewer's job, inside the handlers.
 */
final readonly class ApiPrincipal implements AuthenticatedPrincipal
{
    public const string VIA_SESSION = 'session';

    public const string VIA_TOKEN = 'token';

    public const string VIA_MCP = 'mcp';

    /** @param list<string> $scopes */
    public function __construct(
        public ?User $user,
        public string $via,
        public array $scopes,
    ) {}

    public static function anonymous(): self
    {
        return new self(null, self::VIA_TOKEN, []);
    }

    public function isAuthenticated(): bool
    {
        return $this->user !== null;
    }

    public function hasScope(string $scope): bool
    {
        return $this->user !== null && (in_array($scope, $this->scopes, true) || in_array('*', $this->scopes, true));
    }

    public function can(string $permission): bool
    {
        return $permission === ProviderAdministration::PERMISSION
            && $this->user !== null
            && app(ProviderAdministration::class)->allows($this->user);
    }

    public function allowsGroup(?string $group): bool
    {
        return $group === null;
    }
}
