<?php

declare(strict_types=1);

namespace App\Api\V1;

use App\Api\V1\Handlers\ClaimHandler;
use App\Api\V1\Handlers\ContextHandler;
use App\Api\V1\Handlers\ItemHandler;
use App\Api\V1\Handlers\ListHandler;
use App\Api\V1\Handlers\MemberHandler;
use App\Api\V1\Handlers\MessageHandler;
use App\Api\V1\Handlers\NotificationHandler;
use Bherila\McpLaravelBridge\Capabilities\Effect;
use Bherila\McpLaravelBridge\Capabilities\McpBinding;
use Bherila\McpLaravelBridge\Capabilities\Operation;
use Bherila\McpLaravelBridge\Capabilities\OperationRegistry;
use Bherila\McpLaravelBridge\Capabilities\Requirement;
use Bherila\McpLaravelBridge\Capabilities\RestBinding;
use Bherila\McpLaravelBridge\Capabilities\WriteSafety;

/**
 * The one operation registry. REST routes (/api/v1), the OpenAPI document, the MCP tools
 * and the TypeScript client are all derived from these declarations; nothing else
 * declares an operation.
 *
 * Every read path goes through the visibility projections ({@see Handlers}), so the
 * schemas below mark guest-only fields as optional: an owner's response never has them.
 */
final class Operations
{
    public const string ROUTE_PREFIX = 'api.v1.';

    /** @var list<Operation>|null */
    private static ?array $definitions = null;

    public static function registry(): OperationRegistry
    {
        return (new OperationRegistry)->register(...self::definitions());
    }

    /**
     * The route action serving each operation.
     *
     * @return array{class-string, string}
     */
    public static function action(Operation $operation): array
    {
        $handler = $operation->extensions['handler'] ?? null;

        return is_array($handler) && isset($handler[0], $handler[1]) && is_string($handler[0]) && class_exists($handler[0]) && is_string($handler[1])
            ? [$handler[0], $handler[1]]
            : throw new \LogicException("Operation [{$operation->id}] has no handler.");
    }

    /** @return list<Operation> */
    public static function definitions(): array
    {
        return self::$definitions ??= self::build();
    }

    /** @return list<Operation> */
    private static function build(): array
    {
        $list = self::listSchema();
        $item = self::itemSchema();
        $message = self::messageSchema();
        $member = self::memberSchema();
        $preferences = self::preferencesSchema();
        $listId = Schema::id('The list id.');
        $itemId = Schema::id('The item id.');
        $memberId = Schema::id('The member id.');
        $listFields = [
            'title' => Schema::string(120, 'For example "Katherine\'s birthday list 2027".', min: 1),
            'occasion' => Schema::enum(self::OCCASIONS),
            'event_date' => Schema::date('The occasion\'s date, if it has one.', nullable: true),
            'description' => Schema::string(2000, 'A note for the people invited.', nullable: true),
            'linked_url' => Schema::string(2048, 'An https link to another app, such as a wedding gallery.', nullable: true),
        ];
        $itemFields = [
            'name' => Schema::string(200, min: 1),
            'url' => Schema::string(2048, 'An http or https link to the item.', nullable: true),
            'price_estimate_cents' => Schema::integer('Estimated price in minor units.', nullable: true),
            'currency' => Schema::string(3, 'ISO 4217 code; defaults to USD.', min: 3),
            'notes' => Schema::string(5000, nullable: true),
            'quantity' => Schema::integer('How many are wanted, for example 8 place settings.', 1, 1000),
        ];
        $empty = Schema::object([]);
        $ok = Schema::object(['ok' => Schema::boolean()], ['ok']);

        return [
            self::op('context.get', 'Get context', 'Who you are, the scopes this credential carries, and which operations are withheld from it and why. Call this first.',
                Effect::Read, Requirement::authenticated(), 'GET', '/context', [ContextHandler::class, 'show'], $empty, self::contextSchema()),

            self::op('lists.list', 'List lists', 'Your own lists and the lists shared with you. Owner cards never show claim data.',
                Effect::Read, new Requirement(['lists:read']), 'GET', '/lists', [ListHandler::class, 'index'],
                Schema::object(['scope' => Schema::enum(['all', 'mine', 'shared'], 'mine: lists you own; shared: lists you were invited to. Defaults to all.')]),
                Schema::object(['lists' => Schema::list($list, 200)], ['lists'])),
            self::op('lists.get', 'Get list', 'One list with its items, as your role on it lets you see it.',
                Effect::Read, new Requirement(['lists:read']), 'GET', '/lists/{list}', [ListHandler::class, 'show'],
                Schema::object(['list' => $listId], ['list']),
                Schema::object(['list' => $list, 'items' => Schema::list($item, 500)], ['list', 'items'])),
            self::op('lists.create', 'Create list', 'Make a new list. You become its owner.',
                Effect::LocalWrite, new Requirement(['lists:write']), 'POST', '/lists', [ListHandler::class, 'store'],
                Schema::object($listFields, ['title', 'occasion']), Schema::object(['list' => $list], ['list']), [201]),
            self::op('lists.update', 'Update list', 'Change a list you own. Send only the fields to change.',
                Effect::LocalWrite, new Requirement(['lists:write']), 'PATCH', '/lists/{list}', [ListHandler::class, 'update'],
                Schema::object(['list' => $listId, ...$listFields], ['list']), Schema::object(['list' => $list], ['list'])),
            self::op('lists.archive', 'Archive list', 'Archive a list you own. Guests keep read access to what they claimed.',
                Effect::LocalWrite, new Requirement(['lists:write']), 'POST', '/lists/{list}/archive', [ListHandler::class, 'archive'],
                Schema::object(['list' => $listId], ['list']), Schema::object(['list' => $list], ['list'])),

            self::op('items.create', 'Add item', 'Add an item to a list you own.',
                Effect::LocalWrite, new Requirement(['lists:write']), 'POST', '/lists/{list}/items', [ItemHandler::class, 'store'],
                Schema::object(['list' => $listId, ...$itemFields], ['list', 'name']), Schema::object(['item' => $item], ['item']), [201]),
            self::op('items.update', 'Update item', 'Change an item on a list you own. Send only the fields to change.',
                Effect::LocalWrite, new Requirement(['lists:write']), 'PATCH', '/items/{item}', [ItemHandler::class, 'update'],
                Schema::object(['item' => $itemId, ...$itemFields], ['item']), Schema::object(['item' => $item], ['item'])),
            self::op('items.delete', 'Remove item', 'Remove an item from a list you own.',
                Effect::Destructive, new Requirement(['lists:write']), 'DELETE', '/items/{item}', [ItemHandler::class, 'destroy'],
                Schema::object(['item' => $itemId], ['item']), $ok),
            self::op('items.reorder', 'Reorder items', 'Set the order of a list\'s items: every item id, first to last.',
                Effect::LocalWrite, new Requirement(['lists:write']), 'POST', '/lists/{list}/items/reorder', [ItemHandler::class, 'reorder'],
                Schema::object(['list' => $listId, 'item_ids' => Schema::list($itemId, 500)], ['list', 'item_ids']), $ok, idempotent: true),

            self::op('claims.claim', 'Claim item', 'Say you will get an item on a list shared with you. Only guests can claim, and the owners never learn it.',
                Effect::LocalWrite, new Requirement(['claims:write']), 'POST', '/items/{item}/claim', [ClaimHandler::class, 'claim'],
                Schema::object(['item' => $itemId, 'quantity' => Schema::integer('How many you will get. Defaults to 1.', 1, 1000)], ['item']),
                Schema::object(['item' => $item], ['item']), idempotent: true),
            self::op('claims.release', 'Put item back', 'Withdraw your claim on an item, so someone else can get it.',
                Effect::LocalWrite, new Requirement(['claims:write']), 'DELETE', '/items/{item}/claim', [ClaimHandler::class, 'release'],
                Schema::object(['item' => $itemId], ['item']), Schema::object(['item' => $item], ['item']), idempotent: true),

            self::op('messages.list', 'List messages', 'An item\'s conversation, as your role lets you see it. Each message names its audience.',
                Effect::Read, new Requirement(['lists:read']), 'GET', '/items/{item}/messages', [MessageHandler::class, 'index'],
                Schema::object(['item' => $itemId], ['item']), Schema::object(['messages' => Schema::list($message, 500)], ['messages'])),
            self::op('messages.post', 'Post message', 'Post in an item\'s conversation. audience "guests" (the default, "Family only") is never shown to the list\'s owners; "everyone" asks the owners. An owner\'s message is always "everyone".',
                Effect::LocalWrite, new Requirement(['messages:write']), 'POST', '/items/{item}/messages', [MessageHandler::class, 'store'],
                Schema::object(['item' => $itemId, 'body' => Schema::string(5000, 'Plain text.', min: 1), 'audience' => Schema::enum(self::AUDIENCES, 'Defaults to guests.')], ['item', 'body']),
                Schema::object(['message' => $message], ['message']), [201]),

            self::op('members.list', 'List members', 'Who is on a list you own, with their invitation status.',
                Effect::Read, new Requirement(['members:read']), 'GET', '/lists/{list}/members', [MemberHandler::class, 'index'],
                Schema::object(['list' => $listId], ['list']), Schema::object(['members' => Schema::list($member, 200)], ['members'])),
            self::op('members.invite', 'Invite member', 'Invite someone to a list you own by email. They get an invitation email.',
                Effect::ExternalWrite, new Requirement(['members:write']), 'POST', '/lists/{list}/members', [MemberHandler::class, 'store'],
                Schema::object(['list' => $listId, 'email' => Schema::string(254, min: 3), 'name' => Schema::string(120, nullable: true), 'note' => Schema::string(1000, nullable: true)], ['list', 'email']),
                Schema::object(['member' => $member], ['member']), [201]),
            self::op('members.resend', 'Resend invitation', 'Send a pending member their invitation again.',
                Effect::ExternalWrite, new Requirement(['members:write']), 'POST', '/lists/{list}/members/{member}/resend', [MemberHandler::class, 'resend'],
                Schema::object(['list' => $listId, 'member' => $memberId], ['list', 'member']), Schema::object(['member' => $member], ['member'])),
            self::op('members.remove', 'Remove member', 'Take someone off a list you own.',
                Effect::Destructive, new Requirement(['members:write']), 'DELETE', '/lists/{list}/members/{member}', [MemberHandler::class, 'destroy'],
                Schema::object(['list' => $listId, 'member' => $memberId], ['list', 'member']), $ok),
            self::op('invites.suggest', 'Suggest people', 'People who share a list with you and are not on this one yet, matched by name or email prefix (at most 8).',
                Effect::Read, new Requirement(['members:read']), 'GET', '/lists/{list}/invite-suggestions', [MemberHandler::class, 'suggest'],
                Schema::object(['list' => $listId, 'q' => Schema::string(120, 'Name or email prefix.')], ['list']),
                Schema::object(['suggestions' => Schema::list(Schema::object([
                    'name' => Schema::string(255), 'email' => Schema::string(254), 'shared_lists' => Schema::integer('How many lists you share.'),
                ], ['name', 'email', 'shared_lists']), 8)], ['suggestions'])),

            self::op('notifications.preferences.get', 'Get notification preferences', 'Which notifications you get, by email and by push.',
                Effect::Read, new Requirement(['notifications:read']), 'GET', '/notification-preferences', [NotificationHandler::class, 'show'],
                $empty, Schema::object(['preferences' => $preferences], ['preferences'])),
            self::op('notifications.preferences.update', 'Update notification preferences', 'Turn notification types on or off per channel. Send only what changes.',
                Effect::LocalWrite, new Requirement(['notifications:write']), 'PATCH', '/notification-preferences', [NotificationHandler::class, 'update'],
                Schema::object(['preferences' => self::preferencesSchema(required: false)], ['preferences']), Schema::object(['preferences' => $preferences], ['preferences']), idempotent: true),
            self::op('push.subscriptions.create', 'Add push subscription', 'Register this browser\'s Web Push subscription.',
                Effect::LocalWrite, new Requirement(['notifications:write']), 'POST', '/push-subscriptions', [NotificationHandler::class, 'subscribe'],
                Schema::object([
                    'endpoint' => Schema::string(2048, 'The push service URL (https).', min: 1),
                    'keys' => Schema::object(['p256dh' => Schema::string(255, min: 1), 'auth' => Schema::string(255, min: 1)], ['p256dh', 'auth']),
                ], ['endpoint', 'keys']),
                Schema::object(['subscription' => Schema::object(['id' => Schema::id('The subscription id.')], ['id'])], ['subscription']), [201], idempotent: true),
            self::op('push.subscriptions.delete', 'Remove push subscription', 'Stop push notifications to one browser.',
                Effect::Destructive, new Requirement(['notifications:write']), 'DELETE', '/push-subscriptions/{subscription}', [NotificationHandler::class, 'unsubscribe'],
                Schema::object(['subscription' => Schema::id('The subscription id.')], ['subscription']), $ok, idempotent: true),
        ];
    }

    public const array OCCASIONS = ['birthday', 'christmas', 'wedding', 'baby_shower', 'mothers_day', 'fathers_day', 'anniversary', 'other'];

    public const array AUDIENCES = ['guests', 'everyone'];

    public const array NOTIFICATION_TYPES = ['messages', 'invitations', 'new_items', 'reminders'];

    /**
     * @param  array{class-string, string}  $handler
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $output
     * @param  list<int>  $statuses
     */
    private static function op(
        string $id, string $title, string $description, Effect $effect, Requirement $requirement,
        string $method, string $path, array $handler, array $input, array $output, array $statuses = [200], ?bool $idempotent = null,
    ): Operation {
        preg_match_all('/\{([^}]+)\}/', $path, $matches);

        return new Operation(
            id: $id,
            title: $title,
            description: $description,
            effect: $effect,
            requirement: $requirement,
            idempotent: $idempotent,
            safety: $effect->readOnly() ? new WriteSafety : new WriteSafety(note: 'Acts as you, under the same rules as the website.'),
            rest: new RestBinding($method, $path, routeName: self::ROUTE_PREFIX.$id, pathParameters: $matches[1], successStatuses: $statuses),
            mcp: new McpBinding(name: str_replace('.', '_', $id)),
            input: $input,
            output: $output,
            extensions: ['handler' => $handler],
        );
    }

    /** @return array<string, mixed> */
    private static function contextSchema(): array
    {
        return Schema::object([
            'user' => Schema::object(['id' => Schema::integer(), 'name' => Schema::string(255), 'email' => Schema::string(254)], ['id', 'name', 'email']),
            'via' => Schema::enum(['session', 'token', 'mcp'], 'How this request authenticated.'),
            'scopes' => Schema::list(Schema::string(64), 50),
            'available' => Schema::list(Schema::string(64), 100, 'Operations this credential may call.'),
            'withheld' => Schema::list(Schema::object([
                'operation' => Schema::string(64),
                'reason' => Schema::string(64, 'For example missing_scope.'),
                'detail' => Schema::string(500),
            ], ['operation', 'reason', 'detail']), 100, 'Operations this credential may not call, each with the reason.'),
        ], ['user', 'via', 'scopes', 'available', 'withheld']);
    }

    /** @return array<string, mixed> */
    private static function listSchema(): array
    {
        return Schema::object([
            'id' => Schema::id('The list id.'),
            'title' => Schema::string(120),
            'occasion' => Schema::enum(self::OCCASIONS),
            'event_date' => Schema::date(nullable: true),
            'description' => Schema::string(2000, nullable: true),
            'linked_url' => Schema::string(2048, nullable: true),
            'archived_at' => Schema::dateTime(nullable: true),
            'role' => Schema::enum(['owner', 'guest'], 'Your role on the list.'),
            'item_count' => Schema::integer(),
            'member_count' => Schema::integer('Shared with this many people.'),
            'available_count' => Schema::integer('Guests only: items still available.'),
            'claimed_by_you_count' => Schema::integer('Guests only: items you claimed.'),
        ], ['id', 'title', 'occasion', 'event_date', 'description', 'linked_url', 'archived_at', 'role', 'item_count']);
    }

    /** @return array<string, mixed> */
    private static function itemSchema(): array
    {
        return Schema::object([
            'id' => Schema::id('The item id.'),
            'list_id' => Schema::id('The list id.'),
            'name' => Schema::string(200),
            'url' => Schema::string(2048, nullable: true),
            'price_estimate_cents' => Schema::integer(nullable: true),
            'currency' => Schema::string(3),
            'notes' => Schema::string(5000, nullable: true),
            'quantity' => Schema::integer(min: 1),
            'position' => Schema::integer(),
            'question_count' => Schema::integer('Messages to or from the owners.'),
            'claimed_quantity' => Schema::integer('Guests only.'),
            'you_claimed' => Schema::integer('Guests only: how many you claimed.'),
            'claims' => Schema::list(Schema::object([
                'user_name' => Schema::string(255), 'quantity' => Schema::integer(min: 1), 'you' => Schema::boolean(),
            ], ['user_name', 'quantity', 'you']), 100, 'Guests only.'),
            'message_count' => Schema::integer('Guests only: every message you can see.'),
        ], ['id', 'list_id', 'name', 'url', 'price_estimate_cents', 'currency', 'notes', 'quantity', 'position']);
    }

    /** @return array<string, mixed> */
    private static function messageSchema(): array
    {
        return Schema::object([
            'id' => Schema::id('The message id.'),
            'item_id' => Schema::id('The item id.'),
            'author_name' => Schema::string(255, 'Null for a system notice.', nullable: true),
            'audience' => Schema::enum(self::AUDIENCES),
            'source' => Schema::enum(['web', 'email', 'api', 'system']),
            'body' => Schema::string(5000),
            'created_at' => Schema::dateTime(),
        ], ['id', 'item_id', 'author_name', 'audience', 'source', 'body', 'created_at']);
    }

    /** @return array<string, mixed> */
    private static function memberSchema(): array
    {
        return Schema::object([
            'id' => Schema::id('The member id.'),
            'email' => Schema::string(254),
            'name' => Schema::string(255, nullable: true),
            'role' => Schema::enum(['owner', 'guest']),
            'status' => Schema::enum(['pending', 'joined']),
            'invited_at' => Schema::dateTime(nullable: true),
            'joined_at' => Schema::dateTime(nullable: true),
        ], ['id', 'email', 'name', 'role', 'status', 'invited_at', 'joined_at']);
    }

    /** @return array<string, mixed> */
    private static function preferencesSchema(bool $required = true): array
    {
        $channels = Schema::object(['email' => Schema::boolean(), 'push' => Schema::boolean()], $required ? ['email', 'push'] : []);

        return Schema::object(array_fill_keys(self::NOTIFICATION_TYPES, $channels), $required ? self::NOTIFICATION_TYPES : []);
    }
}
