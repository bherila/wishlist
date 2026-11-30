<?php

namespace App\Providers;

use App\Domain\Lists\Mail\EmailHeldReplyNotifier;
use App\Domain\Lists\Mail\ListFollowerDirectory;
use App\Domain\Lists\Mail\ListReplyParticipants;
use App\Domain\Lists\Mail\ListThreads;
use App\Domain\Lists\Mail\PostEmailedReply;
use App\Mail\Recipients\FollowerDirectory;
use App\Models\Item;
use App\Support\InboundMail\Contracts\HeldReplyNotifier;
use App\Support\InboundMail\Contracts\ReplyHandler;
use App\Support\InboundMail\Contracts\ReplyParticipants;
use App\Support\InboundMail\ReplyAddress;
use Illuminate\Support\ServiceProvider;

/**
 * Wires the mail and push layers to the lists domain (docs/MAIL.md, "Binding the domain").
 *
 * The contracts InboundMailServiceProvider defaults with bindIf are bound here to domain
 * adapters. The domain-event listeners live in app/Listeners/Lists and are registered by event
 * discovery, once each (tests/Feature/Lists/ListenerRegistrationTest.php pins that).
 */
class ListNotificationsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(ReplyHandler::class, PostEmailedReply::class);
        $this->app->bind(ReplyParticipants::class, ListReplyParticipants::class);
        $this->app->bind(HeldReplyNotifier::class, EmailHeldReplyNotifier::class);
        $this->app->bind(FollowerDirectory::class, ListFollowerDirectory::class);
    }

    public function boot(): void
    {
        // A deleted item's reply addresses stop working, inside the delete's own transaction.
        // (Soft and forced deletes both fire `deleted`.)
        Item::deleted(function (Item $item): void {
            app(ReplyAddress::class)->revokeForSubject(ListThreads::subject($item));
        });
    }
}
