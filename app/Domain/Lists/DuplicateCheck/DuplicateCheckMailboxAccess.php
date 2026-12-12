<?php

namespace App\Domain\Lists\DuplicateCheck;

use App\Domain\Lists\ListViewer;
use App\Models\Gift;
use App\Models\Item;
use App\Models\User;
use Bherila\GenAiLaravel\Contracts\MailboxAccessResolver;
use Bherila\GenAiLaravel\Mcp\ExecutionContext;
use Bherila\GenAiLaravel\Mcp\Models\McpMailbox;
use Bherila\GenAiLaravel\Mcp\Models\McpRequest;
use Illuminate\Http\Request;
use Laravel\Passport\AccessToken;

/**
 * Who may drain a duplicate-check mailbox: only its owner, over an MCP token that can record
 * gifts (claims:write), and for a queued question only while they are still a guest of the
 * item's list. Checked again on every claim, renewal and completion.
 */
final class DuplicateCheckMailboxAccess implements MailboxAccessResolver
{
    /** The OAuth scope the mailbox tools ride on: the mailbox holds the person's own gifts. */
    public const string SCOPE = 'claims:write';

    public function resolve(Request $request): ?ExecutionContext
    {
        $user = $request->user('api');
        if (! $user instanceof User || ! $user->tokenCan(self::SCOPE)) {
            return null;
        }
        $token = $user->token();
        $client = $token instanceof AccessToken ? ($token->toArray()['oauth_client_id'] ?? null) : null;

        return new ExecutionContext(
            principalKey: sprintf('wishlist:user:%d:client:%s', $user->id, hash('sha256', is_string($client) && $client !== '' ? $client : 'unknown')),
            mailboxIds: array_values(McpMailbox::query()
                ->where('owner_type', User::class)->where('owner_id', (string) $user->id)->where('enabled', true)
                ->pluck('id')->map(static fn (mixed $id): string => (string) $id)->all()),
            scopes: ['genai:read', 'genai:work'],
        );
    }

    public function authorize(ExecutionContext $context, McpMailbox $mailbox, string $ability, ?McpRequest $request = null): bool
    {
        $userId = preg_match('/^wishlist:user:(\d+):client:[a-f0-9]{64}$/D', $context->principalKey, $m) === 1 ? (int) $m[1] : null;
        if ($userId === null || ! $context->can($ability) || ! $mailbox->enabled
            || $mailbox->owner_type !== User::class || ! hash_equals($mailbox->owner_id, (string) $userId)) {
            return false;
        }
        $user = User::query()->find($userId);
        if (! $user instanceof User) {
            return false;
        }
        if ($request === null) {
            return true;
        }
        $metadata = $request->metadata ?? [];
        if ((int) ($metadata['wishlist_user_id'] ?? 0) !== $userId) {
            return false;
        }
        if (isset($metadata['owned_gift_id'])) {
            $gift = Gift::query()->find((string) $metadata['owned_gift_id']);

            return $gift instanceof Gift && $gift->user_id === $userId && ListViewer::for($user, $gift->list)->isGuest();
        }
        $item = Item::query()->find((string) ($metadata['wishlist_item_id'] ?? ''));

        return $item instanceof Item && ListViewer::for($user, $item->list)->isGuest();
    }
}
