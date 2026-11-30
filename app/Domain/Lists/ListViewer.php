<?php

namespace App\Domain\Lists;

use App\Models\Item;
use App\Models\ListMember;
use App\Models\User;
use App\Models\WishList;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * The one place that decides what a user is to a list: `owner`, `guest` or `none`.
 *
 * Every read path (web, REST, MCP, mail, push, counts, search, exports) projects through
 * the role decided here (see Projections\*). A `none` viewer gets a 404 (ModelNotFoundException),
 * never a 403, so the existence of a list is never confirmed to a stranger. A member who
 * may see the list but not do something gets a 403 (AuthorizationException).
 *
 * Only an active member bound to the user counts: a pending invitation (no user yet) and a
 * removed member are `none`.
 */
final readonly class ListViewer
{
    private function __construct(
        public User $user,
        public WishList $list,
        public ViewerRole $role,
        public ?ListMember $member,
    ) {}

    public static function for(User $user, WishList $list): self
    {
        $member = $list->members()
            ->where('user_id', $user->id)
            ->whereNull('removed_at')
            // Should a user hold two rows on one list, the owner row wins: owner-side is blind.
            ->orderByRaw("case when role = 'owner' then 0 else 1 end")
            ->first();

        $role = match ($member?->role) {
            MemberRole::Owner => ViewerRole::Owner,
            MemberRole::Guest => ViewerRole::Guest,
            null => ViewerRole::None,
        };

        return new self($user, $list, $role, $member);
    }

    /** The viewer of an item's list; a deleted item is a 404 like a list the user is not on. */
    public static function forItem(User $user, Item $item): self
    {
        if ($item->trashed()) {
            throw (new ModelNotFoundException)->setModel(Item::class, [$item->id]);
        }

        return self::for($user, $item->list);
    }

    public function isOwner(): bool
    {
        return $this->role === ViewerRole::Owner;
    }

    public function isGuest(): bool
    {
        return $this->role === ViewerRole::Guest;
    }

    public function isMember(): bool
    {
        return $this->role !== ViewerRole::None;
    }

    /** A member, else 404. Returns the viewer for chaining. */
    public function mustSee(): self
    {
        if (! $this->isMember()) {
            throw (new ModelNotFoundException)->setModel(WishList::class, [$this->list->id]);
        }

        return $this;
    }

    /** An owner: a stranger gets 404, a guest 403. */
    public function mustOwn(): self
    {
        $this->mustSee();

        if (! $this->isOwner()) {
            throw new AuthorizationException('Only the list\'s owners can do that.');
        }

        return $this;
    }

    /** A guest: a stranger gets 404, an owner 403. Claims are for guests only. */
    public function mustBeGuest(): self
    {
        $this->mustSee();

        if (! $this->isGuest()) {
            throw new AuthorizationException('Only guests can do that.');
        }

        return $this;
    }

    /**
     * The audiences this viewer may read.
     *
     * @return list<MessageAudience>
     */
    public function readableAudiences(): array
    {
        return match ($this->role) {
            ViewerRole::Owner => [MessageAudience::Everyone],
            ViewerRole::Guest => [MessageAudience::Guests, MessageAudience::Everyone],
            ViewerRole::None => [],
        };
    }

    public function canRead(MessageAudience $audience): bool
    {
        return in_array($audience, $this->readableAudiences(), true);
    }
}
