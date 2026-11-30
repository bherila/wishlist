<?php

namespace App\Domain\Lists\Mail;

use App\Domain\Lists\Actions\PostMessage;
use App\Domain\Lists\MessageSource;
use App\Models\Item;
use App\Models\ItemMessage;
use App\Models\User;
use App\Support\InboundMail\AcceptedReply;
use App\Support\InboundMail\Contracts\ReplyHandler;
use Illuminate\Auth\Access\AuthorizationException;
use UnexpectedValueException;

/**
 * Posts an emailed reply through PostMessage, the action the web composer uses, so it gets the
 * same validation, ListViewer authorization (a removed member is refused), follow and
 * notifications. The audience is the token's lane; PostMessage forces `everyone` for an owner
 * whatever the token says.
 *
 * Idempotent per inbound message: a delivery the pipeline resumes after a crash finds the
 * message it already posted (same Message-ID, item and author) and does nothing.
 */
final class PostEmailedReply implements ReplyHandler
{
    public function __construct(private readonly PostMessage $postMessage) {}

    public function handle(AcceptedReply $reply): void
    {
        if ($reply->subject->type !== ListThreads::SUBJECT_TYPE) {
            throw new UnexpectedValueException('Replies can only be posted to items.');
        }

        // Throws for a deleted item or a missing account: recorded as failed, never posted.
        $item = Item::query()->findOrFail($reply->subject->id);
        $author = User::query()->findOrFail($reply->authorUserId);
        if (! $author->canLogin()) {
            throw new AuthorizationException('The account is disabled.');
        }

        $alreadyPosted = ItemMessage::query()
            ->where('email_message_id', $reply->messageId)
            ->where('item_id', $item->id)
            ->where('author_id', $author->id)
            ->exists();
        if ($alreadyPosted) {
            return;
        }

        $this->postMessage->handle(
            $author,
            $item,
            ['body' => $reply->body, 'audience' => $reply->audience->value],
            MessageSource::Email,
            $reply->messageId,
        );
    }
}
