<?php

namespace App\Domain\Lists\Actions;

use App\Domain\Lists\Events\MessagePosted;
use App\Domain\Lists\ListViewer;
use App\Domain\Lists\MessageAudience;
use App\Domain\Lists\MessageSource;
use App\Domain\Lists\Projections\Projections;
use App\Models\Item;
use App\Models\ItemFollower;
use App\Models\ItemMessage;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * messages.post: any member. A guest's message defaults to `guests` ("Family only"); an
 * owner's is always `everyone`, whatever was asked. The author follows the item. Web, API and
 * inbound email all post through here. Never touches the item's or the list's updated_at.
 * Returns the message as the author sees it.
 */
final class PostMessage
{
    /**
     * @param  array<string, mixed>  $input  body, audience?
     * @return array<string, mixed>
     */
    public function handle(
        User $actor,
        Item $item,
        array $input,
        MessageSource $source = MessageSource::Web,
        ?string $emailMessageId = null,
    ): array {
        $viewer = ListViewer::forItem($actor, $item)->mustSee();
        $data = Validator::make($input, [
            'body' => 'required|string|max:5000',
            'audience' => 'sometimes|nullable|string|in:'.implode(',', MessageAudience::values()),
        ])->validate();

        $body = trim((string) $data['body']);
        if ($body === '') {
            throw ValidationException::withMessages(['body' => 'Write a message.']);
        }

        $audience = $viewer->isOwner()
            ? MessageAudience::Everyone
            : MessageAudience::tryFrom((string) ($data['audience'] ?? '')) ?? MessageAudience::Guests;

        $message = DB::transaction(function () use ($actor, $item, $body, $audience, $source, $emailMessageId): ItemMessage {
            $message = new ItemMessage([
                'item_id' => $item->id,
                'author_id' => $actor->id,
                'audience' => $audience,
                'body' => $body,
                'source' => $source === MessageSource::System ? MessageSource::Web : $source,
                'email_message_id' => $emailMessageId,
            ]);
            $message->save();
            ItemFollower::follow($item, $actor);

            return $message;
        });

        MessagePosted::dispatch($message);

        return Projections::for($viewer)->message($message->setRelation('author', $actor));
    }
}
