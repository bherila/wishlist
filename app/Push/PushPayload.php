<?php

namespace App\Push;

/**
 * Builds one kind of push notification from domain data. Every implementation is discovered by
 * the owner-blind census (tests/Support/OwnerSurfaces/Sources/PushPayloadSource.php) and must be
 * classified there, so a new kind of push cannot skip the audience review.
 */
interface PushPayload
{
    public function toPushMessage(): PushMessage;
}
