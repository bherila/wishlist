<?php

namespace Tests\Feature\Lists;

use App\Domain\Lists\Events\InvitationRequested;
use App\Domain\Lists\Events\ItemAdded;
use App\Domain\Lists\Events\ItemChangedAfterClaim;
use App\Domain\Lists\Events\ItemClaimed;
use App\Domain\Lists\Events\ItemReleased;
use App\Domain\Lists\Events\MemberRemoved;
use App\Domain\Lists\Events\MessagePosted;
use App\Listeners\Lists\QueueNewItemsAnnouncement;
use App\Listeners\Lists\RevokeProviderInvitation;
use App\Listeners\Lists\RevokeRemovedMemberReplyTokens;
use App\Listeners\Lists\SendInvitation;
use App\Listeners\Lists\SendMessageNotifications;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Event;
use ReflectionClass;
use Tests\TestCase;

/**
 * Event discovery registers app/Listeners. A listener registered twice (discovered and listed
 * by hand) sends every email twice, so each domain event's listeners are pinned exactly, and
 * claims, releases and post-claim edits have none: they notify nobody (the edit's notice is a
 * message, sent by SendMessageNotifications).
 */
final class ListenerRegistrationTest extends TestCase
{
    public function test_each_domain_event_has_exactly_its_listeners_once(): void
    {
        $expected = [
            MessagePosted::class => [SendMessageNotifications::class],
            InvitationRequested::class => [SendInvitation::class],
            ItemAdded::class => [QueueNewItemsAnnouncement::class],
            MemberRemoved::class => [RevokeProviderInvitation::class, RevokeRemovedMemberReplyTokens::class],
            ItemClaimed::class => [],
            ItemReleased::class => [],
            ItemChangedAfterClaim::class => [],
        ];

        $listeners = Event::getRawListeners();
        foreach ($expected as $event => $classes) {
            $raw = $listeners[$event] ?? [];
            $registered = array_map(
                fn (mixed $listener): string => is_string($listener) ? explode('@', $listener)[0] : (is_array($listener) && is_string($listener[0] ?? null) ? $listener[0] : 'closure'),
                is_array($raw) ? array_values($raw) : [$raw],
            );
            sort($registered);
            $this->assertSame($classes, $registered, $event);
        }
    }

    public function test_the_listeners_that_send_are_queued_and_the_revocation_is_not(): void
    {
        $queued = fn (string $class): bool => class_exists($class) && (new ReflectionClass($class))->implementsInterface(ShouldQueue::class);

        $this->assertTrue($queued(SendMessageNotifications::class));
        $this->assertTrue($queued(SendInvitation::class));
        $this->assertTrue($queued(RevokeProviderInvitation::class));
        // Reply addresses stop working when the member is removed, not when a worker gets to it.
        $this->assertFalse($queued(RevokeRemovedMemberReplyTokens::class));
    }
}
