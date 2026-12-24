<?php

namespace App\Domain\Lists\Invitations;

use App\Domain\Lists\Emails;
use App\Domain\Lists\InvitationLimits;
use App\Domain\Lists\ListEventType;
use App\Domain\Lists\ListViewer;
use App\Domain\Lists\MemberRole;
use App\Models\ListEvent;
use App\Models\ListLink;
use App\Models\ListMember;
use App\Models\User;
use App\Models\WishList;
use BWH\Auth\OAuth\Admissions\ApplicationAdmissionsUnavailable;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationException;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationNotPermitted;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationRateLimited;
use BWH\Auth\OAuth\Invitations\ApplicationInviteLinks;
use BWH\Auth\OAuth\Invitations\StoredInviteLinks;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use SensitiveParameter;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Links an owner shares themselves, by text message say. Whoever uses one first joins the list as
 * a guest. Email is still the ordinary way to invite someone, and the only way to make a co-owner:
 * a link can be passed on.
 *
 * The identity provider owns the link, so one link both lets a newcomer sign up and stops working
 * once used. There are two ways onto the list:
 *
 * - **No account here yet:** they sign up through the link at the provider, which records who used
 *   it. They are on the list when they first sign in here (claimFor).
 * - **An account already:** they join from the link's page here (join), which ends the link at the
 *   provider first, so nobody else can use it.
 *
 * Web only, never an API operation: the address is a bearer credential (docs/IDENTITY.md).
 */
final class ListLinks
{
    /** Most links waiting on one list. */
    public const MAX_ACTIVE = 20;

    public function __construct(
        private readonly ApplicationInviteLinks $provider,
        private readonly StoredInviteLinks $stored,
    ) {}

    public function make(User $actor, WishList $list, ?string $label): ListLink
    {
        ListViewer::for($actor, $list)->mustOwn();
        abort_if($this->waiting($list)->count() >= self::MAX_ACTIVE, 422, 'This list already has '.self::MAX_ACTIVE.' links that nobody has used. Cancel one first.');
        InvitationLimits::hit($actor, $list);

        $made = $this->ask(fn () => $this->provider->createLink(self::subject($actor), ['list' => $list->id]));

        return ListLink::keepInviteLink($made, ['list_id' => $list->id, 'label' => $label, 'created_by_id' => $actor->id]);
    }

    /** @return Collection<int, ListLink> links that still work, or were used by someone who has not opened the list */
    public function waiting(WishList $list): Collection
    {
        return ListLink::query()->where('list_id', $list->id)->unclaimed()->orderBy('id')->get()
            ->filter(fn (ListLink $link): bool => $link->inviteLinkStatus() !== 'expired')->values();
    }

    /** Learn which links were used, at most once a minute for each list. */
    public function refresh(WishList $list): void
    {
        $links = $this->waiting($list)->where('status', 'active');
        if ($links->isEmpty() || ! Cache::add('list-links-refreshed:'.$list->id, true, 60)) {
            return;
        }
        foreach ($links->load('creator')->groupBy('created_by_id') as $theirs) {
            try {
                $this->stored->refresh(self::subject($theirs->firstOrFail()->creator), $theirs);
            } catch (ApplicationInvitationException|InvalidArgumentException|HttpException) {
                // The list is still right about everyone who has joined.
            }
        }
    }

    public function cancel(User $actor, ListLink $link): void
    {
        ListViewer::for($actor, $link->list)->mustOwn();
        $this->exclusively($link, function (ListLink $link): void {
            abort_if($link->joined_at !== null || $this->end($link) === 'used', 409, 'Someone already joined with this link.');
        });
    }

    /** The link a visitor opened, over or not. */
    public function find(#[SensitiveParameter] string $code): ?ListLink
    {
        return ListLink::query()->inviteCode($code)->with(['list', 'creator'])->first();
    }

    /** Whether it can still bring someone onto the list. */
    public static function works(ListLink $link): bool
    {
        return $link->inviteLinkStatus() === 'active' && $link->provider_url !== null && self::makerOwns($link);
    }

    /** Someone with an account joins from the link's page. */
    public function join(User $user, ListLink $link): void
    {
        $this->exclusively($link, function (ListLink $link) use ($user): void {
            if (ListViewer::for($user, $link->list)->isMember()) {
                return; // On the list already: the link still works for someone else.
            }
            abort_unless(self::works($link), 410, 'This link was already used or has ended.');
            abort_if($this->end($link) === 'used', 410, 'Someone else just used this link.');
            $this->admit($user, $link);
        });
    }

    /**
     * Put someone who just signed in on the lists of the links they used at the provider. Never
     * stops a sign-in: what fails now is tried again the next time they sign in or open the link.
     */
    public function claimFor(User $user): int
    {
        if ($user->oauth_subject === null || ! ListLink::query()->unclaimed()->exists()) {
            return 0;
        }
        $claimed = 0;
        try {
            foreach (ListLink::query()->unclaimed()->whereIn('provider_link_id', $this->stored->usedBy($user->oauth_subject))->get() as $link) {
                try {
                    $this->exclusively($link, function (ListLink $link) use ($user, &$claimed): void {
                        if ($link->joined_at === null && self::makerOwns($link)) {
                            $link->recordInviteLinkStatus('used');
                            $this->admit($user, $link);
                            $claimed++;
                        }
                    });
                } catch (HttpException $refused) {
                    // This one only: their other links may still work.
                    Log::warning('list links: not claimed', ['user_id' => $user->id, 'link_id' => $link->id, 'reason' => $refused->getMessage()]);
                }
            }
        } catch (ApplicationAdmissionsUnavailable $unavailable) {
            Log::warning('list links: could not read who used them', ['reason' => $unavailable->reason]);
        } catch (Throwable $failure) {
            report($failure);
        }

        return $claimed;
    }

    /** Someone who no longer owns the list cannot let others in. */
    private static function makerOwns(ListLink $link): bool
    {
        return ListViewer::for($link->creator, $link->list)->isOwner();
    }

    private function admit(User $user, ListLink $link): void
    {
        DB::transaction(function () use ($user, $link): void {
            WishList::query()->whereKey($link->list_id)->lockForUpdate()->first();
            $email = Emails::normalize($user->email);
            $rows = ListMember::query()->where('list_id', $link->list_id)->where(fn ($q) => $q->where('user_id', $user->id)->orWhere('email', $email))->get();
            $member = $rows->first(fn (ListMember $row): bool => $row->user_id === $user->id && $row->isActive())
                ?? $rows->firstWhere('email', $email) ?? $rows->first();
            abort_if($member !== null && $member->isActive() && $member->user_id !== null && $member->user_id !== $user->id, 409, 'Your address is already on this list with another account.');

            if ($member === null || $member->user_id !== $user->id || ! $member->isActive()) {
                // Invited by email as well: that invitation decides what they are.
                $role = $member !== null && $member->isActive() ? $member->role : MemberRole::Guest;
                $member ??= new ListMember(['list_id' => $link->list_id, 'email' => $email]);
                $member->fill([
                    'user_id' => $user->id, 'role' => $role, 'invited_by_id' => $link->created_by_id,
                    'invited_at' => $link->created_at, 'joined_at' => now(), 'removed_at' => null,
                ]);
                $member->provider_invitation_link = null;
                $member->save();
                ListEvent::record(ListEventType::MemberJoined, $link->list_id, $user, memberId: $member->id, data: ['link' => $link->id]);
            }
            $link->forceFill(['member_id' => $member->id, 'joined_at' => now(), 'status' => 'used', 'code' => null, 'provider_url' => null])->save();
        });
    }

    /** End the link at the provider: `revoked`, or `used` when someone was first. */
    private function end(ListLink $link): string
    {
        return $this->ask(fn (): string => $this->stored->cancel($link, self::subject($link->creator)));
    }

    /**
     * One person at a time, each seeing what the one before did.
     *
     * @param  Closure(ListLink): void  $work
     */
    private function exclusively(ListLink $link, Closure $work): void
    {
        try {
            $this->stored->exclusively($link, function () use ($link, $work): void {
                $current = ListLink::query()->with(['list', 'creator'])->find($link->id);
                abort_if($current === null, 410, 'This link was already used or has ended.');
                $work($current);
            });
        } catch (LockTimeoutException) {
            throw new HttpException(409, 'Someone is using this link right now. Try again.');
        }
    }

    private static function subject(User $user): string
    {
        return $user->oauth_subject ?? throw new HttpException(403, 'Your account cannot make links.');
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $request
     * @return T
     */
    private function ask(Closure $request): mixed
    {
        try {
            return $request();
        } catch (ApplicationInvitationException $failure) {
            if (! $failure instanceof ApplicationInvitationNotPermitted && ! $failure instanceof ApplicationInvitationRateLimited) {
                Log::warning('list links: the provider refused', ['error' => $failure->error->value]);
            }

            throw match (true) {
                $failure instanceof ApplicationInvitationNotPermitted => new HttpException(403, 'You cannot invite new people right now. Someone who already uses '.config('app.name').' can still be added by email.', $failure),
                $failure instanceof ApplicationInvitationRateLimited => new HttpException(429, 'Too many links for now. Try again later.', $failure),
                default => new HttpException(503, 'Links are not available right now. Try again later.', $failure),
            };
        }
    }
}
