<?php

namespace App\Domain\Lists\Events;

use App\Models\ItemMessage;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A message was posted on an item (by a person, or a system notice). Compute recipients with
 * App\Domain\Lists\MessageRecipients::for($message), which applies the audience rules: owners
 * never receive a `guests` message.
 */
final class MessagePosted implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly ItemMessage $message) {}
}
