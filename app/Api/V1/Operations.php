<?php

declare(strict_types=1);

namespace App\Api\V1;

use App\Api\V1\Handlers\AdminSettingsHandler;
use App\Api\V1\Handlers\AdminSetupHandler;
use App\Api\V1\Handlers\AiKeyHandler;
use App\Api\V1\Handlers\AlreadyHaveHandler;
use App\Api\V1\Handlers\ClaimHandler;
use App\Api\V1\Handlers\ContextHandler;
use App\Api\V1\Handlers\GiftHandler;
use App\Api\V1\Handlers\ItemHandler;
use App\Api\V1\Handlers\ListHandler;
use App\Api\V1\Handlers\MemberHandler;
use App\Api\V1\Handlers\MessageHandler;
use App\Api\V1\Handlers\NotificationHandler;
use App\Domain\Lists\Actions\SuggestItemDetails;
use App\Domain\Lists\Projections\ListProjection;
use App\Domain\Lists\Validation\AlreadyHaveRules;
use App\Domain\Lists\Validation\ItemRules;
use App\Models\UserAiKey;
use App\Support\ProviderAdministration;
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

    /**
     * Operations that share a budget with another surface: the same limiter the push
     * layer's session routes use, or the invitation budget (each sends email).
     */
    public const array SHARED_LIMITERS = [
        'members.invite' => 'api-invites',
        'members.resend' => 'api-invites',
        'admin.members.invite' => 'api-invites',
        'push.subscriptions.create' => 'push-subscriptions',
        'push.subscriptions.delete' => 'push-subscriptions',
        'notifications.preferences.update' => 'notification-preferences',
    ];

    /**
     * The limiter of an operation's own bucket, beyond the per-caller `api` limiter:
     * every write gets one, counted for REST and MCP calls alike. Null for a read.
     */
    public static function limiter(Operation $operation): ?string
    {
        if (isset(self::SHARED_LIMITERS[$operation->id])) {
            return self::SHARED_LIMITERS[$operation->id];
        }

        return $operation->effect->readOnly() ? null : 'api.'.$operation->id;
    }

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
        $summary = self::listSummarySchema();
        $detail = self::listDetailSchema();
        $item = self::itemSchema();
        $message = self::messageSchema();
        $member = self::memberSchema();
        $preferences = self::preferencesSchema();
        $listId = Schema::id('The list id.');
        $itemId = Schema::id('The item id.');
        $giftId = Schema::id('The gift id, from a list\'s gifts.');
        $giftFields = [
            'name' => Schema::string(200, 'What you got them, for example "Blue rain jacket".', min: 1),
            'notes' => Schema::string(1000, nullable: true),
        ];
        $alreadyHaveId = Schema::id('The entry id, from a list\'s already_have.');
        $alreadyHaveFields = [
            'name' => Schema::string(AlreadyHaveRules::NAME_MAX, 'What you already have, for example "Le Creuset 5.5 qt Dutch oven".', min: 1),
            'url' => Schema::string(2048, 'An http or https link to it.', nullable: true),
            'notes' => Schema::string(AlreadyHaveRules::NOTES_MAX, nullable: true),
        ];
        $memberId = ['type' => ['integer', 'string'], 'description' => 'The member id.', 'maxLength' => 26, 'minimum' => 1];
        $recording = [
            'on_behalf_of' => Schema::integer('Use another joined guest’s membership id from members.list. They are notified.', 1),
            'recording_note' => Schema::string(500, 'Only the giver and recorder see this note.', nullable: true),
        ];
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
            'self_purchased' => Schema::boolean('Owner already bought this for a guest to give. Send amount_paid_cents when true. False clears purchase details.'),
            'amount_paid_cents' => Schema::integer('Exact amount paid per unit. A value enables self-purchase, null clears it.', nullable: true),
            'purchase_notes' => Schema::string(1000, 'Handoff details visible to everyone on the list.', nullable: true),
            'price_estimate_cents' => Schema::integer('Estimated price in minor units.', nullable: true),
            'currency' => Schema::string(3, 'ISO 4217 code; defaults to USD.', min: 3),
            'notes' => Schema::string(5000, nullable: true),
            'specs' => ['anyOf' => [self::specsSchema(), ['type' => 'null']], 'description' => 'Structured details such as Size or Colour, in display order. Replaces every detail; send [] or null to clear them.'],
            'options' => ['anyOf' => [self::optionsSchema(), ['type' => 'null']], 'description' => 'Other ways to get this item, such as other shops, models or used listings; any one of them is fine, and a claim covers whichever the guest buys. Keep the main pick in name and url. Replaces every option; send [] or null to clear them.'],
            'priority' => Schema::enum(ItemRules::PRIORITIES, 'How much you want it: high shows as "Most wanted", low as "Just an idea". Defaults to normal.'),
            'substitutes' => Schema::enum(ItemRules::SUBSTITUTES, 'exact_only: only this exact item; similar_ok: something similar is fine; null: not said.', nullable: true),
            'quantity' => Schema::integer('How many are wanted, for example 8 place settings.', 1, 1000),
        ];
        $empty = Schema::object([]);
        $none = self::data(['type' => 'null']);
        $ownerId = Schema::integer('The user id returned by admin_users_search. This person must own the named list.', 1);
        $adminRead = new Requirement(['lists:read'], permissions: [ProviderAdministration::PERMISSION]);
        $adminWrite = new Requirement(['lists:write'], permissions: [ProviderAdministration::PERMISSION]);
        $inviteEmails = Schema::list(Schema::string(254, min: 3), 20);
        $inviteNote = Schema::string(1000, nullable: true);
        $role = Schema::enum(self::ROLES, 'guest (the default for an invitation) sees and claims gifts; owner co-owns the list and never sees claims.');
        $adminMembers = new Requirement(['members:write'], permissions: [ProviderAdministration::PERMISSION]);
        $inviteResult = Schema::object([
            'members' => Schema::list($member, 20),
            'failed' => Schema::list(Schema::object(['email' => Schema::string(254), 'code' => Schema::enum(['already_member', 'invalid', 'rate_limited']), 'message' => Schema::string(500)], ['email', 'code', 'message']), 20, 'Addresses not invited, each with a code and the reason.'),
        ], ['members', 'failed']);

        return [
            self::op('context.get', 'Get context', 'Who you are, the scopes this credential carries, and which operations are withheld from it and why. Call this first.',
                Effect::Read, Requirement::authenticated(), 'GET', '/context', [ContextHandler::class, 'show'], $empty, self::data(self::contextSchema())),

            self::op('admin.users.search', 'Find a wishlist owner', 'Find existing users by name or email (at most 25); narrow the search if needed. Administrator only. Use the returned id for owner setup.',
                Effect::Read, $adminRead, 'GET', '/admin/users', [AdminSetupHandler::class, 'users'],
                Schema::object(['q' => Schema::string(120, min: 2)], ['q']), self::data(Schema::list(self::personSchema(), 25))),
            self::op('admin.lists.list', 'List another user’s wishlists', 'Lists owned by the selected user, including archived lists. Owner view only: no gift claims or guest-only messages.',
                Effect::Read, $adminRead, 'GET', '/admin/users/{user}/lists', [AdminSetupHandler::class, 'lists'],
                Schema::object(['user' => $ownerId], ['user']), self::data(Schema::list($summary, 500))),
            self::op('admin.lists.get', 'Read a wishlist for owner setup', 'Read as the selected owner. Never exposes claims or family-only messages. Administrator only.',
                Effect::Read, $adminRead, 'GET', '/admin/users/{user}/lists/{list}', [AdminSetupHandler::class, 'show'],
                Schema::object(['user' => $ownerId, 'list' => $listId], ['user', 'list']), self::data($detail)),
            self::op('admin.lists.create', 'Create a wishlist for another user', 'Create a list owned by the selected user, not the administrator. Confirm the intended owner and list details before creating it. Audited owner setup only.',
                Effect::LocalWrite, $adminWrite, 'POST', '/admin/users/{user}/lists', [AdminSetupHandler::class, 'create'],
                Schema::object(['user' => $ownerId, ...$listFields], ['user', 'title', 'occasion']), self::data($detail), [201]),
            self::op('admin.lists.update', 'Edit another user’s wishlist', 'Edit a list the selected user owns. Confirm the owner and changes first. Administrator only; audited.',
                Effect::LocalWrite, $adminWrite, 'PUT', '/admin/users/{user}/lists/{list}', [AdminSetupHandler::class, 'update'],
                Schema::object(['user' => $ownerId, 'list' => $listId, ...$listFields], ['user', 'list']), self::data($detail), idempotent: true),
            self::op('admin.items.create', 'Add an item for another user', 'Add an item to a list the selected user owns. Confirm the owner, list and item first. Administrator only; audited.',
                Effect::LocalWrite, $adminWrite, 'POST', '/admin/users/{user}/lists/{list}/items', [AdminSetupHandler::class, 'addItem'],
                Schema::object(['user' => $ownerId, 'list' => $listId, ...$itemFields], ['user', 'list', 'name']), self::data($item), [201]),
            self::op('admin.items.update', 'Edit an item for another user', 'Edit an item on a list the selected user owns. Owner view only. Administrator only; audited.',
                Effect::LocalWrite, $adminWrite, 'PUT', '/admin/users/{user}/items/{item}', [AdminSetupHandler::class, 'updateItem'],
                Schema::object(['user' => $ownerId, 'item' => $itemId, ...$itemFields], ['user', 'item']), self::data($item), idempotent: true),
            self::op('admin.items.delete', 'Remove an item for another user', 'Remove an item on a list the selected user owns. Confirm this deletion first. Administrator only; audited.',
                Effect::Destructive, $adminWrite, 'DELETE', '/admin/users/{user}/items/{item}', [AdminSetupHandler::class, 'deleteItem'],
                Schema::object(['user' => $ownerId, 'item' => $itemId], ['user', 'item']), $none),
            self::op('admin.items.reorder', 'Order items for another user', 'Reorder all items on a list the selected user owns. Administrator only; audited.',
                Effect::LocalWrite, $adminWrite, 'POST', '/admin/users/{user}/lists/{list}/items/reorder', [AdminSetupHandler::class, 'reorder'],
                Schema::object(['user' => $ownerId, 'list' => $listId, 'item_ids' => Schema::list($itemId, 2000)], ['user', 'list', 'item_ids']), $none, idempotent: true),
            self::op('admin.members.list', 'List members for another user', 'Who is on a list the selected user owns, with each member\'s id, role and invitation status. Administrator only.',
                Effect::Read, new Requirement(['members:read'], permissions: [ProviderAdministration::PERMISSION]), 'GET', '/admin/users/{user}/lists/{list}/members', [AdminSetupHandler::class, 'members'],
                Schema::object(['user' => $ownerId, 'list' => $listId], ['user', 'list']), self::data(Schema::list($member, 1000))),
            self::op('admin.members.invite', 'Invite people for another user', 'Invite people by email to a list the selected user owns, as that owner: each gets an invitation email from them, as a guest or (role owner) a co-owner. Confirm the owner, list, addresses and role first. Administrator only; audited.',
                Effect::ExternalWrite, $adminMembers, 'POST', '/admin/users/{user}/lists/{list}/members', [AdminSetupHandler::class, 'invite'],
                Schema::object(['user' => $ownerId, 'list' => $listId, 'emails' => $inviteEmails, 'note' => $inviteNote, 'role' => $role], ['user', 'list', 'emails']), self::data($inviteResult), [201]),
            self::op('admin.members.update', 'Change a member\'s role for another user', 'Make a member of a list the selected user owns a co-owner or a guest. An owner never sees claims, a co-owner included; the list\'s last owner cannot be made a guest. Find member ids with admin.members.list. Administrator only; audited.',
                Effect::LocalWrite, $adminMembers, 'PUT', '/admin/users/{user}/lists/{list}/members/{member}', [AdminSetupHandler::class, 'updateMember'],
                Schema::object(['user' => $ownerId, 'list' => $listId, 'member' => $memberId, 'role' => $role], ['user', 'list', 'member', 'role']), self::data($member), idempotent: true),
            self::op('admin.settings.get', 'Get deployment settings', 'The deployment\'s environment settings, each as set or not set, with a value shown only when it is harmless (never a key, secret, password or token), and what they add up to: the duplicate check, code mode, MCP, mail and the queue. Administrator only.',
                Effect::Read, $adminRead, 'GET', '/admin/settings', [AdminSettingsHandler::class, 'show'], $empty, self::data(self::adminSettingsSchema())),

            self::op('lists.list', 'List lists', 'Your own lists (mine) and the lists shared with you (shared). Your own lists never show claim data.',
                Effect::Read, new Requirement(['lists:read']), 'GET', '/lists', [ListHandler::class, 'index'], $empty,
                self::data(Schema::object(['mine' => Schema::list($summary, 500), 'shared' => Schema::list($summary, 500)], ['mine', 'shared']))),
            self::op('lists.get', 'Get list', 'One list with its items, as your role on it (role) lets you see it.',
                Effect::Read, new Requirement(['lists:read']), 'GET', '/lists/{list}', [ListHandler::class, 'show'],
                Schema::object(['list' => $listId], ['list']), self::data($detail)),
            self::op('lists.create', 'Create list', 'Make a new list. You become its owner.',
                Effect::LocalWrite, new Requirement(['lists:write']), 'POST', '/lists', [ListHandler::class, 'store'],
                Schema::object($listFields, ['title', 'occasion']), self::data($detail), [201]),
            self::op('lists.update', 'Update list', 'Change a list you own. Send only the fields to change.',
                Effect::LocalWrite, new Requirement(['lists:write']), 'PUT', '/lists/{list}', [ListHandler::class, 'update'],
                Schema::object(['list' => $listId, ...$listFields], ['list']), self::data($detail), idempotent: true),
            self::op('lists.archive', 'Archive list', 'Archive a list you own.',
                Effect::LocalWrite, new Requirement(['lists:write']), 'POST', '/lists/{list}/archive', [ListHandler::class, 'archive'],
                Schema::object(['list' => $listId], ['list']), self::data($detail), idempotent: true),

            self::op('items.create', 'Add item', 'Add an item to a list you own. When several products or listings would each do (other shops, models, used listings), add one item with the main pick in name and url and the rest in options, not one item each.',
                Effect::LocalWrite, new Requirement(['lists:write']), 'POST', '/lists/{list}/items', [ItemHandler::class, 'store'],
                Schema::object(['list' => $listId, ...$itemFields], ['list', 'name']), self::data($item), [201]),
            self::op('items.update', 'Update item', 'Change an item on a list you own. Send only the fields to change.',
                Effect::LocalWrite, new Requirement(['lists:write']), 'PUT', '/items/{item}', [ItemHandler::class, 'update'],
                Schema::object(['item' => $itemId, ...$itemFields], ['item']), self::data($item), idempotent: true),
            self::op('items.delete', 'Remove item', 'Remove an item from a list you own.',
                Effect::Destructive, new Requirement(['lists:write']), 'DELETE', '/items/{item}', [ItemHandler::class, 'destroy'],
                Schema::object(['item' => $itemId], ['item']), $none),
            self::op('items.move_to_already_have', 'Move item to Already have', 'Remove an item from a list you own and keep its name, link and first 500 characters of notes in Already have. Other item details are discarded.',
                Effect::Destructive, new Requirement(['lists:write']), 'POST', '/items/{item}/move-to-already-have', [ItemHandler::class, 'moveToAlreadyHave'],
                Schema::object(['item' => $itemId], ['item']), $none),
            self::op('items.reorder', 'Reorder items', 'Set the order of a list\'s items: every item id, first to last.',
                Effect::LocalWrite, new Requirement(['lists:write']), 'POST', '/lists/{list}/items/reorder', [ItemHandler::class, 'reorder'],
                Schema::object(['list' => $listId, 'item_ids' => Schema::list($itemId, 2000)], ['list', 'item_ids']), $none, idempotent: true),
            self::op('items.suggest_details', 'Suggest item details', 'Details (Size, Colour, ...) you already used on items of lists you own, newest first, with up to '.SuggestItemDetails::VALUES_PER_NAME.' values each, to reuse when adding an item.',
                Effect::Read, new Requirement(['lists:read']), 'GET', '/item-detail-suggestions', [ItemHandler::class, 'suggestDetails'], $empty,
                self::data(Schema::list(Schema::object([
                    'name' => Schema::string(ItemRules::SPEC_NAME_MAX),
                    'values' => Schema::list(Schema::string(ItemRules::SPEC_VALUE_MAX), SuggestItemDetails::VALUES_PER_NAME),
                ], ['name', 'values']), SuggestItemDetails::NAMES))),
            self::op('already_have.create', 'Add something you already have', 'Tell the people on a list you own about something you already have, so nobody buys it again. Everyone on the list sees it; nobody can claim it.',
                Effect::LocalWrite, new Requirement(['lists:write']), 'POST', '/lists/{list}/already-have', [AlreadyHaveHandler::class, 'store'],
                Schema::object(['list' => $listId, ...$alreadyHaveFields], ['list', 'name']), self::data(self::alreadyHaveSchema()), [201]),
            self::op('already_have.update', 'Edit something you already have', 'Change an entry in a list\'s "Already have". Send only the fields to change.',
                Effect::LocalWrite, new Requirement(['lists:write']), 'PUT', '/already-have/{entry}', [AlreadyHaveHandler::class, 'update'],
                Schema::object(['entry' => $alreadyHaveId, ...$alreadyHaveFields], ['entry']), self::data(self::alreadyHaveSchema()), idempotent: true),
            self::op('already_have.delete', 'Remove something you already have', 'Remove an entry from a list\'s "Already have".',
                Effect::Destructive, new Requirement(['lists:write']), 'DELETE', '/already-have/{entry}', [AlreadyHaveHandler::class, 'destroy'],
                Schema::object(['entry' => $alreadyHaveId], ['entry']), self::data(Schema::object(['id' => $alreadyHaveId, 'removed' => Schema::boolean()], ['id', 'removed'])), idempotent: true),
            self::op('items.follow', 'Follow item', 'Get emails and pushes for new messages on an item.',
                Effect::LocalWrite, new Requirement(['notifications:write']), 'POST', '/items/{item}/follow', [ItemHandler::class, 'follow'],
                Schema::object(['item' => $itemId], ['item']), $none, idempotent: true),
            self::op('items.unfollow', 'Mute item', 'Stop emails and pushes for an item\'s messages.',
                Effect::LocalWrite, new Requirement(['notifications:write']), 'DELETE', '/items/{item}/follow', [ItemHandler::class, 'unfollow'],
                Schema::object(['item' => $itemId], ['item']), $none, idempotent: true),

            self::op('claims.claim', 'Claim item', 'Say you will get an item on a list shared with you. Only guests can claim, and the owners never learn it.',
                Effect::LocalWrite, new Requirement(['claims:write']), 'POST', '/items/{item}/claim', [ClaimHandler::class, 'claim'],
                Schema::object(['item' => $itemId, 'quantity' => Schema::integer('How many you will get. Defaults to 1.', 1, 1000)], ['item']),
                self::data($item), idempotent: true),
            self::op('claims.claim_on_behalf', 'Claim for another guest', 'Reserve immediately for another guest and notify them. Never replaces their existing claim.',
                Effect::ExternalWrite, new Requirement(['claims:write']), 'POST', '/items/{item}/claim-on-behalf', [ClaimHandler::class, 'record'],
                Schema::object(['item' => $itemId, ...$recording, 'quantity' => Schema::integer('Units to reserve.', 1, 1000), 'done' => Schema::boolean('Already bought, or handed over for an owner purchase.')], ['item', 'on_behalf_of']), self::data($item)),
            self::op('claims.withdraw', 'Withdraw a recording', 'Withdraw a claim you recorded for someone else before they confirm.',
                Effect::Destructive, new Requirement(['claims:write']), 'POST', '/items/{item}/withdraw-recording', [ClaimHandler::class, 'withdraw'],
                Schema::object(['item' => $itemId, 'recording' => Schema::string(26, 'The recording.id from the claim.')], ['item', 'recording']), self::data($item), idempotent: true),
            self::op('claims.update', 'Update your claim', 'Confirm a recorded claim or update your progress. Other guests see completion. Reimbursement stays private to you.',
                Effect::LocalWrite, new Requirement(['claims:write']), 'PUT', '/items/{item}/claim', [ClaimHandler::class, 'update'],
                Schema::object(['item' => $itemId, 'confirm' => Schema::boolean('True to adopt a claim recorded for you.'), 'done' => Schema::boolean('For owner purchases this means handed over. Otherwise bought, wrapped or given.'), 'reimbursed' => Schema::boolean('Owner purchases only. Track your reimbursement separately.')], ['item']),
                self::data($item), idempotent: true),
            self::op('claims.release', 'Put item back', 'Withdraw your claim on an item, so someone else can get it.',
                Effect::LocalWrite, new Requirement(['claims:write']), 'DELETE', '/items/{item}/claim', [ClaimHandler::class, 'release'],
                Schema::object(['item' => $itemId], ['item']), self::data($item), idempotent: true),
            self::op('gifts.create', 'Record another gift', 'Record something you or another guest got the owner that is not on the list, so the other guests do not buy it too. The owners never see it.',
                Effect::ExternalWrite, new Requirement(['claims:write']), 'POST', '/lists/{list}/gifts', [GiftHandler::class, 'store'],
                Schema::object(['list' => $listId, ...$giftFields, ...$recording], ['list', 'name']), self::data(self::giftSchema()), [201]),
            self::op('gifts.update', 'Edit another gift', 'As the giver, confirm or change a gift recorded for you, edit your own gift, or dismiss a warning.',
                Effect::LocalWrite, new Requirement(['claims:write']), 'PUT', '/gifts/{gift}', [GiftHandler::class, 'update'],
                Schema::object(['gift' => $giftId, ...$giftFields, 'confirm' => Schema::boolean('True to adopt a gift recorded for you.'), 'dismiss_warning' => Schema::string(64, 'Dismiss your current already_have_warning by token.')], ['gift']), self::data(self::giftSchema()), idempotent: true),
            self::op('gifts.delete', 'Remove another gift', 'Remove your gift or withdraw an unconfirmed gift you recorded for another guest.',
                Effect::Destructive, new Requirement(['claims:write']), 'DELETE', '/gifts/{gift}', [GiftHandler::class, 'destroy'],
                Schema::object(['gift' => $giftId], ['gift']), self::data(Schema::object(['id' => $giftId, 'removed' => Schema::boolean()], ['id', 'removed'])), idempotent: true),
            self::op('gifts.matches.create', 'Suggest a gift match', 'Say an item on the list may be another gift a guest already got (a gift id from the list\'s gifts). The giver then links or dismisses it. Guests only.',
                Effect::LocalWrite, new Requirement(['claims:write']), 'POST', '/gifts/{gift}/matches', [GiftHandler::class, 'propose'],
                Schema::object(['gift' => $giftId, 'item' => $itemId, 'reason' => Schema::string(500, 'Why they look like the same thing.', nullable: true)], ['gift', 'item']), self::data(self::matchSchema()), [201]),
            self::op('gifts.matches.dismiss', 'Dismiss a gift match', 'The gift you recorded is not that item. It is not suggested again.',
                Effect::LocalWrite, new Requirement(['claims:write']), 'POST', '/gift-matches/{match}/dismiss', [GiftHandler::class, 'dismiss'],
                Schema::object(['match' => Schema::id('The match id, from a list\'s gift_matches.')], ['match']), self::data(self::matchSchema()), idempotent: true),
            self::op('gifts.link', 'Link a gift to an item', 'The item on the list is the other gift you recorded: it becomes your claim on the item, marked done, and the gift entry goes away. Only the giver can link.',
                Effect::LocalWrite, new Requirement(['claims:write']), 'POST', '/gifts/{gift}/link', [GiftHandler::class, 'link'],
                Schema::object(['gift' => $giftId, 'item' => $itemId], ['gift', 'item']), self::data($item)),

            self::op('messages.list', 'List messages', 'An item\'s conversation, as your role lets you see it. Each message names its audience.',
                Effect::Read, new Requirement(['lists:read']), 'GET', '/items/{item}/messages', [MessageHandler::class, 'index'],
                Schema::object(['item' => $itemId, 'before' => Schema::string(26, 'An earlier page\'s next_cursor: the messages before it.')], ['item']),
                self::data(self::threadSchema($item, $message))),
            self::op('messages.post', 'Post message', 'Post in an item\'s conversation. audience "guests" (the default, "Family only") is never shown to the list\'s owners; "everyone" asks the owners. An owner\'s message is always "everyone".',
                Effect::LocalWrite, new Requirement(['messages:write']), 'POST', '/items/{item}/messages', [MessageHandler::class, 'store'],
                Schema::object(['item' => $itemId, 'body' => Schema::string(5000, 'Plain text.', min: 1), 'audience' => Schema::enum(self::AUDIENCES, 'Defaults to guests.')], ['item', 'body']),
                self::data($message), [201]),

            self::op('members.list', 'List members', 'List the members of a list you belong to. Use the id of another joined guest for on_behalf_of. Guests see only their own email address.',
                Effect::Read, new Requirement(['members:read']), 'GET', '/lists/{list}/members', [MemberHandler::class, 'index'],
                Schema::object(['list' => $listId], ['list']), self::data(Schema::list($member, 1000))),
            self::op('members.invite', 'Invite people', 'Invite people to a list you own by email. Each gets an invitation email.',
                Effect::ExternalWrite, new Requirement(['members:write']), 'POST', '/lists/{list}/members', [MemberHandler::class, 'store'],
                Schema::object(['list' => $listId, 'emails' => $inviteEmails, 'note' => $inviteNote, 'role' => $role], ['list', 'emails']),
                self::data($inviteResult), [201]),
            self::op('members.resend', 'Resend invitation', 'Send a member who has not joined their invitation again.',
                Effect::ExternalWrite, new Requirement(['members:write']), 'POST', '/lists/{list}/members/{member}/resend', [MemberHandler::class, 'resend'],
                Schema::object(['list' => $listId, 'member' => $memberId], ['list', 'member']), self::data($member)),
            self::op('members.update', 'Change member role', 'Make a member of a list you own a co-owner or a guest. An owner never sees claims, a co-owner included; the list\'s last owner cannot be made a guest.',
                Effect::LocalWrite, new Requirement(['members:write']), 'PUT', '/lists/{list}/members/{member}', [MemberHandler::class, 'update'],
                Schema::object(['list' => $listId, 'member' => $memberId, 'role' => $role], ['list', 'member', 'role']), self::data($member), idempotent: true),
            self::op('members.remove', 'Remove member', 'Take someone off a list you own.',
                Effect::Destructive, new Requirement(['members:write']), 'DELETE', '/lists/{list}/members/{member}', [MemberHandler::class, 'destroy'],
                Schema::object(['list' => $listId, 'member' => $memberId], ['list', 'member']), $none),
            self::op('invites.suggest', 'Suggest people', 'People who share a list with you and are not on this one yet, matched by name or email prefix (at most 8). An empty q gives suggestion chips.',
                Effect::Read, new Requirement(['members:read']), 'GET', '/lists/{list}/invites/suggest', [MemberHandler::class, 'suggest'],
                Schema::object(['list' => $listId, 'q' => Schema::string(120, 'Name or email prefix.')], ['list']),
                self::data(Schema::list(Schema::object([
                    'user_id' => ['type' => ['integer', 'string'], 'maxLength' => 26],
                    'name' => Schema::string(255),
                    'email' => Schema::string(254),
                    'shared_list_count' => Schema::integer('How many lists you share.'),
                    'shared_list_titles' => Schema::list(Schema::string(120), 5, 'A few of those lists\' titles.'),
                ], ['user_id', 'name', 'email', 'shared_list_count', 'shared_list_titles']), 8))),

            self::op('ai_key.get', 'Get your AI key', 'Whether you set your own model key for the duplicate check (whether a new item is one of your other gifts), and which provider. The key itself is never returned.',
                Effect::Read, new Requirement(['claims:write']), 'GET', '/me/ai-key', [AiKeyHandler::class, 'show'], $empty, self::data(self::aiKeySchema())),
            self::op('ai_key.update', 'Set your AI key', 'Set your own model key (anthropic, gemini or bedrock) for the duplicate check, used when the site\'s key is blank or over its monthly budget. Stored encrypted.',
                Effect::LocalWrite, new Requirement(['claims:write']), 'PUT', '/me/ai-key', [AiKeyHandler::class, 'update'],
                Schema::object([
                    'provider' => Schema::enum(UserAiKey::PROVIDERS),
                    'api_key' => Schema::string(500, 'The key. Never returned.', min: 8),
                    'model' => Schema::string(100, 'A model id; blank for the site\'s default for that provider.', nullable: true),
                    'region' => Schema::string(32, 'bedrock only, for example us-east-1.', nullable: true),
                ], ['provider', 'api_key']), self::data(self::aiKeySchema()), idempotent: true),
            self::op('ai_key.delete', 'Remove your AI key', 'Forget your own model key.',
                Effect::Destructive, new Requirement(['claims:write']), 'DELETE', '/me/ai-key', [AiKeyHandler::class, 'destroy'], $empty, self::data(self::aiKeySchema()), idempotent: true),
            self::op('notifications.preferences.get', 'Get notification preferences', 'Which notifications you get, by email and by push.',
                Effect::Read, new Requirement(['notifications:read']), 'GET', '/notification-preferences', [NotificationHandler::class, 'show'],
                $empty, self::data($preferences)),
            self::op('notifications.preferences.update', 'Update notification preferences', 'Turn notification types on or off per channel. Send only what changes.',
                Effect::LocalWrite, new Requirement(['notifications:write']), 'PUT', '/notification-preferences', [NotificationHandler::class, 'update'],
                Schema::object(['preferences' => self::preferencesSchema(required: false)], ['preferences']), self::data($preferences), idempotent: true),
            self::op('push.subscriptions.create', 'Add push subscription', 'Register this browser\'s Web Push subscription.',
                Effect::LocalWrite, new Requirement(['notifications:write']), 'POST', '/push-subscriptions', [NotificationHandler::class, 'subscribe'],
                Schema::object([
                    'endpoint' => Schema::string(2048, 'The push service URL (https).', min: 1),
                    'keys' => Schema::object(['p256dh' => Schema::string(255, min: 1), 'auth' => Schema::string(255, min: 1)], ['p256dh', 'auth']),
                    'content_encoding' => Schema::enum(['aes128gcm', 'aesgcm'], 'Defaults to aes128gcm.', nullable: true),
                ], ['endpoint', 'keys']),
                self::data(Schema::object(['id' => ['type' => ['integer', 'string'], 'maxLength' => 26]], ['id'])), [201], idempotent: true),
            self::op('push.subscriptions.delete', 'Remove push subscription', 'Stop push notifications to one browser.',
                Effect::Destructive, new Requirement(['notifications:write']), 'DELETE', '/push-subscriptions', [NotificationHandler::class, 'unsubscribe'],
                Schema::object(['endpoint' => Schema::string(2048, 'The push service URL to stop.', min: 1)], ['endpoint']), $none, idempotent: true),
        ];
    }

    public const array OCCASIONS = ['birthday', 'christmas', 'wedding', 'baby_shower', 'mothers_day', 'fathers_day', 'anniversary', 'other'];

    public const array AUDIENCES = ['guests', 'everyone'];

    public const array ROLES = ['guest', 'owner'];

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

    /**
     * Every response is `{data: ...}`.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function data(array $data): array
    {
        return Schema::object(['data' => $data], ['data']);
    }

    // Every list bound below is the domain projection's own query limit
    // (App\Domain\Lists\Projections), so a full result never fails its contract.

    /** @return array<string, mixed> */
    private static function personSchema(): array
    {
        return Schema::object([
            'id' => ['type' => ['integer', 'string'], 'maxLength' => 26],
            'name' => Schema::string(255),
            'email' => Schema::string(254, 'May be withheld.', nullable: true),
        ], ['id', 'name']);
    }

    /** @return array<string, array<string, mixed>> */
    private static function listFields(): array
    {
        return [
            'id' => Schema::id('The list id.'),
            'title' => Schema::string(120),
            'occasion' => Schema::enum(self::OCCASIONS),
            'event_date' => Schema::date(nullable: true),
            'description' => Schema::string(2000, nullable: true),
            'linked_url' => Schema::string(2048, nullable: true),
            'archived_at' => Schema::dateTime(nullable: true),
            'owners' => Schema::list(self::personSchema(), 100, 'The owner-side people: two for a wedding registry.'),
            'item_count' => Schema::integer(),
            'member_count' => Schema::integer('Shared with this many people.'),
            'role' => Schema::enum(['owner', 'guest'], 'Your role on the list. Only a guest\'s view has claim data.'),
            'created_at' => Schema::dateTime(),
            'updated_at' => Schema::dateTime(),
        ];
    }

    private const array LIST_REQUIRED = ['id', 'title', 'occasion', 'event_date', 'description', 'linked_url', 'archived_at', 'owners', 'item_count', 'member_count', 'role'];

    /** @return array<string, mixed> */
    private static function listSummarySchema(): array
    {
        return Schema::object([
            ...self::listFields(),
            'available_count' => Schema::integer('Guests only: units still available across all items.'),
            'total_quantity' => Schema::integer('Guests only: units wanted across all items.'),
            'my_claim_count' => Schema::integer('Guests only: units you claimed.'),
        ], self::LIST_REQUIRED);
    }

    /** @return array<string, mixed> */
    private static function listDetailSchema(): array
    {
        return Schema::object([
            ...self::listFields(),
            'items' => Schema::list(self::itemSchema(), 2000),
            'already_have' => Schema::list(self::alreadyHaveSchema(), AlreadyHaveRules::MAX_PER_LIST, 'Things the owners already have, so nobody buys them again. They cannot be claimed.'),
            'member_id' => ['type' => ['integer', 'string', 'null'], 'maxLength' => 26, 'description' => 'Your member row on the list.'],
            'pending_member_count' => Schema::integer('Owners only: members who have not opened their invitation.'),
            'available_count' => Schema::integer('Guests only: units still available across all items.'),
            'total_quantity' => Schema::integer('Guests only: units wanted across all items.'),
            'my_claim_count' => Schema::integer('Guests only: units you claimed.'),
            'gifts' => Schema::list(self::giftSchema(), 1000, 'Guests only: other gifts guests got the owner that are not on the list.'),
            'gift_matches' => Schema::list(self::matchSchema(), 1000, 'Guests only: items that may be one of those gifts, waiting for the giver to link or dismiss.'),
        ], [...self::LIST_REQUIRED, 'items']);
    }

    /** @return array<string, mixed> */
    private static function adminSettingsSchema(): array
    {
        $nullableString = static fn (int $max): array => Schema::string($max, nullable: true);

        return Schema::object([
            'release' => ['anyOf' => [Schema::object(['id' => $nullableString(100), 'commit' => $nullableString(100), 'created_at' => $nullableString(100)], ['id', 'commit', 'created_at']), ['type' => 'null']], 'description' => 'The deployed release, when the deploy left its marker.'],
            'runtime' => Schema::object([
                'php' => Schema::string(50),
                'laravel' => Schema::string(50),
                'environment' => Schema::string(50),
                'debug' => Schema::boolean(),
                'config_cached' => Schema::boolean('Whether configuration is cached: then a .env edit takes effect only after php artisan config:cache.'),
                'env_file' => Schema::boolean('Whether the .env file could be read.'),
            ], ['php', 'laravel', 'environment', 'debug', 'config_cached', 'env_file']),
            'features' => Schema::list(Schema::object([
                'name' => Schema::string(100),
                'status' => Schema::enum(['on', 'off', 'partial']),
                'detail' => Schema::string(1000),
            ], ['name', 'status', 'detail']), 20),
            'settings' => Schema::list(Schema::object([
                'key' => Schema::string(200),
                'set' => Schema::boolean(),
                'value' => Schema::string(300, 'Shown only for a harmless setting; null when hidden or not set.', nullable: true),
                'hidden' => Schema::boolean('Set, but its value is not shown.'),
                'in_file' => Schema::boolean('Whether the .env file names it.'),
            ], ['key', 'set', 'value', 'hidden', 'in_file']), 1000),
        ], ['release', 'runtime', 'features', 'settings']);
    }

    /** @return array<string, mixed> */
    private static function aiKeySchema(): array
    {
        return Schema::object([
            'configured' => Schema::boolean(),
            'provider' => ['type' => ['string', 'null'], 'enum' => [...UserAiKey::PROVIDERS, null]],
            'model' => Schema::string(100, nullable: true),
            'region' => Schema::string(32, nullable: true),
            'key_ends_with' => Schema::string(4, 'The key\'s last four characters.', nullable: true),
            'updated_at' => ['type' => ['string', 'null'], 'format' => 'date-time'],
        ], ['configured', 'provider', 'model', 'region', 'key_ends_with', 'updated_at']);
    }

    /** @return array<string, mixed> */
    private static function matchSchema(): array
    {
        return Schema::object([
            'id' => Schema::id('The match id.'),
            'gift_id' => Schema::id('The gift id.'),
            'item_id' => Schema::id('The item id.'),
            'source' => Schema::enum(['check', 'guest'], 'check: the duplicate check; guest: a guest or their agent.'),
            'reason' => Schema::string(500, nullable: true),
            'dismissed' => Schema::boolean(),
            'created_at' => Schema::dateTime(),
        ], ['id', 'gift_id', 'item_id', 'source', 'reason', 'dismissed', 'created_at']);
    }

    /** @return array<string, mixed> */
    private static function alreadyHaveSchema(): array
    {
        return Schema::object([
            'id' => Schema::id('The entry id.'),
            'name' => Schema::string(AlreadyHaveRules::NAME_MAX),
            'url' => Schema::string(2048, nullable: true),
            'notes' => Schema::string(AlreadyHaveRules::NOTES_MAX, nullable: true),
            'created_at' => Schema::dateTime(),
        ], ['id', 'name', 'url', 'notes', 'created_at']);
    }

    /** @return array<string, mixed> */
    private static function recordingSchema(): array
    {
        return Schema::object([
            'id' => Schema::string(26),
            'by' => Schema::string(255),
            'note' => Schema::string(500, nullable: true),
            'confirmed' => Schema::boolean(),
            'can_withdraw' => Schema::boolean(),
        ], ['id', 'by', 'note', 'confirmed', 'can_withdraw']);
    }

    /** @return array<string, mixed> */
    private static function giftSchema(): array
    {
        return Schema::object([
            'id' => Schema::id('The gift id.'),
            'name' => Schema::string(200),
            'notes' => Schema::string(1000, nullable: true),
            'user' => self::personSchema(),
            'recording' => self::recordingSchema(),
            'already_have_warning' => Schema::object(['name' => Schema::string(200), 'token' => Schema::string(64)], ['name', 'token']),
            'mine' => Schema::boolean('You are the giver.'),
            'created_at' => Schema::dateTime(),
        ], ['id', 'name', 'notes', 'user', 'mine', 'created_at']);
    }

    /** @return array<string, mixed> */
    private static function itemSchema(): array
    {
        return Schema::object([
            'id' => Schema::id('The item id.'),
            'list_id' => Schema::id('The list id.'),
            'name' => Schema::string(200),
            'url' => Schema::string(2048, nullable: true),
            'self_purchased' => Schema::boolean('Owner already bought this for a guest to give. Send amount_paid_cents when true. False clears purchase details.'),
            'amount_paid_cents' => Schema::integer('Exact amount paid per unit. A value enables self-purchase, null clears it.', nullable: true),
            'purchase_notes' => Schema::string(1000, 'Handoff details visible to everyone on the list.', nullable: true),
            'price_estimate_cents' => Schema::integer(nullable: true),
            'currency' => Schema::string(3),
            'notes' => Schema::string(5000, nullable: true),
            'specs' => self::specsSchema(),
            'options' => self::optionsSchema(),
            'priority' => Schema::enum(ItemRules::PRIORITIES),
            'substitutes' => Schema::enum(ItemRules::SUBSTITUTES, nullable: true),
            'quantity' => Schema::integer(min: 1),
            'position' => Schema::integer(),
            'created_at' => Schema::dateTime(),
            'updated_at' => Schema::dateTime(),
            'question_count' => Schema::integer('Messages to or from the owners (audience everyone).'),
            'claims' => Schema::list(Schema::object([
                'user' => self::personSchema(),
                'quantity' => Schema::integer(min: 1),
                'created_at' => Schema::dateTime(),
                'mine' => Schema::boolean(),
                'recording' => self::recordingSchema(),
                'done' => Schema::boolean('Bought, wrapped or given.'),
            ], ['user', 'quantity', 'created_at', 'mine', 'done']), 1000, 'Guests only.'),
            'claimed_quantity' => Schema::integer('Guests only: units claimed by anyone.'),
            'available' => Schema::integer('Guests only: quantity minus every claim.'),
            'following' => Schema::boolean('Guests only: you get its new messages.'),
            'my_claim_quantity' => Schema::integer('Guests only: how many you claimed.'),
            'my_claim_reimbursed' => Schema::boolean('Guests only. You reimbursed the owner.'),
            'my_claim_done' => Schema::boolean('Guests only: you marked your claim done.'),
            'message_count' => Schema::integer('Guests only: messages in both audiences.'),
        ], ['id', 'list_id', 'name', 'url', 'price_estimate_cents', 'currency', 'notes', 'specs', 'options', 'priority', 'substitutes', 'quantity', 'position', 'question_count']);
    }

    /**
     * An item's details: ordered {name, value} pairs such as Size: M, Colour: navy.
     *
     * @return array<string, mixed>
     */
    private static function specsSchema(): array
    {
        return Schema::list(Schema::object([
            'name' => Schema::string(ItemRules::SPEC_NAME_MAX, 'What the detail is, for example Size, Colour, Brand or Model. Unique per item, ignoring case.', min: 1),
            'value' => Schema::string(ItemRules::SPEC_VALUE_MAX, 'For example M, navy, or "10.5 wide".', min: 1),
            'flexible' => Schema::boolean('Something close to this value is fine ("or similar"). Defaults to false.'),
        ], ['name', 'value']), ItemRules::MAX_SPECS);
    }

    /**
     * An item's other options: alternatives to its main pick, any one of which will do.
     *
     * @return array<string, mixed>
     */
    private static function optionsSchema(): array
    {
        return Schema::list(Schema::object([
            'name' => Schema::string(ItemRules::OPTION_NAME_MAX, 'The model or listing, for example "DryGuy Force Dry".', min: 1),
            'url' => Schema::string(2048, 'An http or https link to it, for example the shop page.', nullable: true),
            'price_estimate_cents' => Schema::integer('Estimated price in minor units, in the item\'s currency.', nullable: true),
            'notes' => Schema::string(ItemRules::OPTION_NOTES_MAX, 'For example "used, good condition".', nullable: true),
        ], ['name']), ItemRules::MAX_OPTIONS);
    }

    /** @return array<string, mixed> */
    private static function messageSchema(): array
    {
        return Schema::object([
            'id' => Schema::id('The message id.'),
            'item_id' => Schema::id('The item id.'),
            'author' => ['anyOf' => [self::personSchema(), ['type' => 'null']], 'description' => 'Null for a system notice.'],
            'mine' => Schema::boolean('You wrote it.'),
            'audience' => Schema::enum(self::AUDIENCES),
            'source' => Schema::enum(['web', 'email', 'api', 'system']),
            'body' => Schema::string(5000),
            'via_email' => Schema::boolean('It arrived by email.'),
            'is_system' => Schema::boolean('A system notice.'),
            'created_at' => Schema::dateTime(),
        ], ['id', 'item_id', 'author', 'mine', 'audience', 'source', 'body', 'created_at']);
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>  $message
     * @return array<string, mixed>
     */
    private static function threadSchema(array $item, array $message): array
    {
        $fields = self::listFields();

        return Schema::object([
            'role' => $fields['role'],
            'list' => Schema::object(['id' => $fields['id'], 'title' => $fields['title'], 'owners' => $fields['owners']], ['id', 'title', 'owners']),
            'item' => $item,
            'messages' => Schema::list($message, ListProjection::MESSAGE_PAGE, 'The newest page, oldest first.'),
            'next_cursor' => Schema::string(26, 'Pass as `before` for the page before this one; null on the first message.', nullable: true),
            'following' => Schema::boolean('Guests only: you get its new messages.'),
            'muted' => Schema::boolean('You muted its emails and pushes.'),
        ], ['role', 'list', 'item', 'messages', 'next_cursor', 'muted']);
    }

    /** @return array<string, mixed> */
    private static function memberSchema(): array
    {
        return Schema::object([
            'id' => ['type' => ['integer', 'string'], 'maxLength' => 26],
            'user_id' => ['type' => ['integer', 'string', 'null'], 'maxLength' => 26],
            'email' => Schema::string(254, 'Shown to owners, and to each member for their own row.', nullable: true),
            'name' => Schema::string(255, nullable: true),
            'role' => Schema::enum(['owner', 'guest']),
            'status' => Schema::enum(['joined', 'invited', 'pending_signup', 'retrying'], 'invited: has an account, has not opened the list; pending_signup: no account yet; retrying (owners only): no account yet, and the sign-up invitation is waiting for the identity provider.'),
            'invited_at' => Schema::dateTime(nullable: true),
            'joined_at' => Schema::dateTime(nullable: true),
        ], ['id', 'user_id', 'email', 'name', 'role', 'status', 'invited_at', 'joined_at']);
    }

    /** @return array<string, mixed> */
    private static function preferencesSchema(bool $required = true): array
    {
        $channels = Schema::object(['email' => Schema::boolean(), 'push' => Schema::boolean()], $required ? ['email', 'push'] : []);

        return Schema::object(array_fill_keys(self::NOTIFICATION_TYPES, $channels), $required ? self::NOTIFICATION_TYPES : []);
    }
}
