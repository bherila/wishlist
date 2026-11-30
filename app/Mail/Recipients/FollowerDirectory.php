<?php

namespace App\Mail\Recipients;

use App\Support\InboundMail\ReplySubject;

/**
 * The domain's answer to "who follows this subject right now?". Stream-independent:
 * the domain implements it over `item_followers`, `list_members` and
 * `notification_preferences`; RecipientPolicy applies the audience rules on top, so
 * the implementation does not have to.
 */
interface FollowerDirectory
{
    /**
     * @return iterable<Follower>
     */
    public function followersOf(ReplySubject $subject): iterable;
}
