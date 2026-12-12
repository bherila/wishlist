<?php

declare(strict_types=1);

namespace App\Api\V1;

use LogicException;

/**
 * The OAuth scope catalog. The set of scopes is derived from the operation registry
 * ({@see Operations::definitions()}); this class only describes them, and refuses a scope
 * the registry uses but nobody described.
 */
final class Scopes
{
    /** Opening an MCP connection. Only the MCP resource admits it. */
    public const string MCP_USE = 'mcp:use';

    private const array DESCRIPTIONS = [
        self::MCP_USE => 'Connect an AI assistant to Wishlist through MCP.',
        'lists:read' => 'See lists, items and conversations you are authorized to access.',
        'lists:write' => 'Create, edit and archive wishlists and items you are authorized to manage.',
        'claims:write' => 'Claim and release items, track progress, record gifts, check for duplicates and record claims or gifts for other guests.',
        'messages:write' => 'Post messages in item conversations.',
        'members:read' => 'See who is on your lists, and suggest people to invite.',
        'members:write' => 'Invite people to your lists, resend invitations and remove members.',
        'notifications:read' => 'See your notification preferences.',
        'notifications:write' => 'Change your notification preferences and push subscriptions.',
    ];

    /**
     * Every scope an operation requires, in registry order.
     *
     * @return list<string>
     */
    public static function rest(): array
    {
        $scopes = [];
        foreach (Operations::definitions() as $operation) {
            foreach ($operation->requirement->scopes as $scope) {
                $scopes[$scope] = true;
            }
        }

        return array_keys($scopes);
    }

    /** @return list<string> */
    public static function mcp(): array
    {
        return [self::MCP_USE, ...self::rest()];
    }

    /** @return array<string, string> identifier => description */
    public static function descriptions(): array
    {
        $descriptions = [];
        foreach (self::mcp() as $scope) {
            $descriptions[$scope] = self::DESCRIPTIONS[$scope] ?? throw new LogicException("Scope [{$scope}] has no description.");
        }

        return $descriptions;
    }
}
