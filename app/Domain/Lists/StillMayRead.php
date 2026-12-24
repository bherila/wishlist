<?php

namespace App\Domain\Lists;

use App\Models\User;
use App\Models\WishList;
use Closure;

/**
 * Queue middleware: an email or push about a list goes out only if the person may still read that
 * audience when the queue gets to it. Who gets it is decided when it is queued; they may have been
 * removed, become an owner or lost their account since.
 */
final readonly class StillMayRead
{
    private function __construct(public string $listId, public int $userId, public MessageAudience $audience) {}

    public static function of(User $user, WishList $list, MessageAudience $audience): self
    {
        return new self($list->id, $user->id, $audience);
    }

    public function handle(object $job, Closure $next): void
    {
        $user = User::query()->find($this->userId);
        $list = WishList::query()->find($this->listId);

        if ($user?->canLogin() === true && $list !== null && ListViewer::for($user, $list)->canRead($this->audience)) {
            $next($job);
        }
    }
}
