<?php

namespace App\Mail\Recipients;

use App\Support\InboundMail\ReplySubject;

/** The default directory until the domain binds one: nobody follows anything. */
final class NoFollowers implements FollowerDirectory
{
    public function followersOf(ReplySubject $subject): iterable
    {
        return [];
    }
}
