<?php

namespace App\Domain\Lists\DuplicateCheck;

use App\Models\Item;
use App\Models\User;
use Bherila\GenAiLaravel\Contracts\CompletionDelivery;
use Bherila\GenAiLaravel\Mcp\Models\McpDelivery;
use Bherila\GenAiLaravel\Mcp\Models\McpRequest;

/**
 * Applies an answer a guest's own AI client gave to a queued duplicate check (genai:mcp:deliver).
 * Idempotent: a match already proposed is left as it is. Anything that no longer fits, such as
 * a deleted item, an item described differently since, or a guest who left the list, is
 * acknowledged and dropped.
 */
final class DuplicateCheckDelivery implements CompletionDelivery
{
    public function __construct(private readonly DuplicateCheck $check) {}

    public function deliver(McpDelivery $delivery): bool
    {
        $request = McpRequest::query()->find((string) $delivery->getAttribute('request_id'));
        if (! $request instanceof McpRequest || $delivery->getAttribute('type') !== 'completed') {
            return true;
        }
        $metadata = $request->metadata ?? [];
        if (isset($metadata['owned_gift_id'])) {
            $result = $delivery->payload['result'] ?? null;
            $calls = is_array($result) && is_array($result['tool_calls'] ?? null) ? $result['tool_calls'] : [];
            foreach ($calls as $call) {
                if (is_array($call) && ($call['name'] ?? null) === DuplicateCheckPrompt::TOOL) {
                    OwnedCheck::apply($metadata, $call);
                    break;
                }
            }

            return true;
        }
        $item = Item::query()->find((string) ($metadata['wishlist_item_id'] ?? ''));
        $giver = User::query()->find((int) ($metadata['wishlist_user_id'] ?? 0));
        $asked = array_values(array_filter((array) ($metadata['wishlist_gift_ids'] ?? []), is_string(...)));
        if (! $item instanceof Item || ! $giver instanceof User) {
            return true;
        }
        // The owner changed the name, notes or link since the question was asked (questions
        // wait up to 14 days): the answer is about another description, and a wrong pair
        // would also take the gift out of later checks. The edit queued a new question.
        if (($metadata['wishlist_item_fingerprint'] ?? null) !== DuplicateCheck::fingerprint($item)) {
            return true;
        }
        $result = $delivery->payload['result'] ?? null;
        $calls = is_array($result) && is_array($result['tool_calls'] ?? null) ? $result['tool_calls'] : [];
        foreach ($calls as $call) {
            if (is_array($call) && ($call['name'] ?? null) === DuplicateCheckPrompt::TOOL) {
                $this->check->apply($item, $giver, DuplicateCheckPrompt::matches($call, $asked));
            }
        }

        return true;
    }
}
