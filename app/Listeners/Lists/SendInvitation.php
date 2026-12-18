<?php

namespace App\Listeners\Lists;

use App\Domain\Lists\AudiencePushPolicy;
use App\Domain\Lists\Events\InvitationRequested;
use App\Domain\Lists\Events\MemberRemoved;
use App\Domain\Lists\Invitations\AddressInvitationLock;
use App\Domain\Lists\Invitations\ProviderInvitationStatus;
use App\Domain\Lists\MessageAudience;
use App\Domain\Lists\Occasion;
use App\Domain\Lists\Push\InvitationPush;
use App\Mail\Data\InvitationData;
use App\Mail\InvitationMail;
use App\Mail\Outbound;
use App\Models\ListMember;
use App\Models\NotificationPreference;
use App\Models\User;
use App\Models\WishList;
use App\Push\NotificationType;
use App\Push\SendsPush;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationConflict;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationError;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationException;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationNotFound;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationRateLimited;
use BWH\Auth\OAuth\Invitations\ApplicationInvitations;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationUnavailable;
use BWH\Auth\OAuth\Invitations\IssuedInvitation;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Delivers an invitation the domain recorded (InviteMember, ResendInvitation).
 *
 * - **The invitee has an account here:** InvitationMail (the co-owner copy for an owner) and an
 *   invitation push, each if their notification preferences allow it.
 * - **No account yet:** ask the identity provider to admit the address
 *   (`ApplicationInvitations`, docs/IDENTITY.md), which emails the sign-up link. The returned
 *   link is a bearer credential: it is stored encrypted on the member row, shown only to the
 *   person who asked (MemberInvitationController), and never logged.
 *
 * A provider that is unavailable, rate limited or busy leaves the row `retrying` and the job is
 * released to try again; after the last attempt it is `failed`, and a resend tries again. A
 * refusal that retrying cannot fix (misconfiguration, an ineligible inviter) is `failed` at once.
 *
 * The provider keeps one pending invitation per address, and a create supersedes it, while the
 * same address can be pending on several lists here. So the invitation belongs to the address:
 * `issue()` resends the address's newest invitation (from any of its rows) before it creates one,
 * and the result is written to every pending row of that address. The link is stored only on rows
 * whose inviter asked for this one; an older copy elsewhere stopped working when it was reissued.
 * All of it runs under the address's AddressInvitationLock, which a revoke also takes, so a revoke
 * never lands between this resend and the rows that share it; a worker that cannot get the lock in
 * time is `retrying` like a busy provider.
 *
 * A member removed while the provider was issuing their invitation gets no link stored, and the
 * invitation is revoked (MemberRemoved → RevokeProviderInvitation) unless the address is still
 * pending on another list. A removal that loaded the row before the invitation landed is covered
 * the other way round: that listener falls back to the removed row's own invitation.
 */
final class SendInvitation implements ShouldQueue
{
    use InteractsWithQueue;

    /** Attempts against an unavailable provider, `BACKOFF` seconds apart. */
    public const ATTEMPTS = 4;

    public const BACKOFF = [60, 300, 900];

    public int $tries = self::ATTEMPTS;

    public function __construct(
        private readonly ApplicationInvitations $invitations,
        private readonly SendsPush $push,
        private readonly AddressInvitationLock $addressLock,
    ) {}

    public function handle(InvitationRequested $event): void
    {
        $member = ListMember::query()->with(['list', 'user'])->find($event->member->id);
        $inviter = User::query()->find($event->inviter->id);
        if ($member === null || $inviter === null || $member->removed_at !== null || $member->joined_at !== null) {
            return;
        }

        if ($member->user !== null) {
            $this->notifyAccount($member, $member->user, $member->list, $inviter, $event->note);

            return;
        }

        $this->askProvider($member, $inviter);
    }

    private function notifyAccount(ListMember $member, User $invitee, WishList $list, User $inviter, ?string $note): void
    {
        $preferences = NotificationPreference::forUser($invitee);

        if ($preferences->wants(NotificationType::Invitations, 'email')) {
            Outbound::send(new InvitationMail(new InvitationData(
                inviterName: $inviter->name,
                inviteeEmail: $invitee->email,
                listTitle: $list->title,
                occasionLabel: self::occasionLabel($list->occasion),
                listUrl: route('lists.show', $list->id),
                eventDateLabel: $list->event_date?->format('F j, Y'),
                itemCount: $list->items()->count(),
                note: $note,
                inviteeIsOwner: $member->isOwner(),
            )));
        }

        // SendsPush checks the push switch; the policy re-checks they are on the list.
        $this->push->toUsers([$invitee], (new InvitationPush($list, $inviter))->toPushMessage(), new AudiencePushPolicy($list, MessageAudience::Everyone));
    }

    private function askProvider(ListMember $member, User $inviter): void
    {
        $actorSubject = $inviter->oauth_subject;
        if ($actorSubject === null) {
            $this->record($member, ProviderInvitationStatus::Failed, 'inviter_not_bound');

            return;
        }

        try {
            // Held from reading the address's newest invitation to sharing the result, so a
            // revoke (or another list's issue) for the same address cannot land in between.
            $removed = $this->addressLock->hold($member->email, fn (): ?ListMember => $this->issueAndStore($member, $inviter, $actorSubject));
        } catch (LockTimeoutException) {
            $this->retryLater($member, ApplicationInvitationError::ConcurrentInvitation->value, null);

            return;
        }

        // Removed while the provider was issuing: the removal had no invitation to end, so end
        // this one the same way a removal does (RevokeProviderInvitation, with its retries). It
        // takes the address lock itself, so this runs after the lock is released.
        if ($removed !== null) {
            MemberRemoved::dispatch($removed, $inviter);
        }
    }

    /**
     * Ask the provider and record the outcome. Returns the member row when it was removed while
     * the provider was issuing (its invitation then needs revoking), else null.
     */
    private function issueAndStore(ListMember $member, User $inviter, string $actorSubject): ?ListMember
    {
        try {
            $issued = $this->issue($member, $actorSubject);
        } catch (ApplicationInvitationUnavailable|ApplicationInvitationRateLimited|ApplicationInvitationConflict $busy) {
            $this->retryLater($member, $busy->error->value, $busy->retryAfter);

            return null;
        } catch (ApplicationInvitationException $refused) {
            $this->record($member, ProviderInvitationStatus::Failed, $refused->error->value);
            Log::warning('invitations: provider refused', ['member_id' => $member->id, 'error' => $refused->error->value]);

            return null;
        } catch (InvalidArgumentException) {
            $this->record($member, ProviderInvitationStatus::Failed, ApplicationInvitationError::InvalidRequest->value);

            return null;
        }

        return $this->store($member, $inviter, $issued);
    }

    /** The provider (or another worker on the same address) is busy: try again, then give up. */
    private function retryLater(ListMember $member, string $error, ?int $retryAfter): void
    {
        $retry = $this->attempts() < self::ATTEMPTS;
        $this->record($member, $retry ? ProviderInvitationStatus::Retrying : ProviderInvitationStatus::Failed, $error);
        Log::warning('invitations: provider unavailable', ['member_id' => $member->id, 'error' => $error, 'will_retry' => $retry]);
        if ($retry) {
            $this->release($retryAfter ?? self::BACKOFF[min($this->attempts(), count(self::BACKOFF)) - 1]);
        }
    }

    /**
     * Write the issued invitation to the member and to every other pending row of the address.
     * Returns the member row when it was removed while the provider was issuing.
     */
    private function store(ListMember $member, User $inviter, IssuedInvitation $issued): ?ListMember
    {
        return DB::transaction(function () use ($member, $inviter, $issued): ?ListMember {
            $rows = self::pendingRowsOf($member->email)->orderBy('id')->lockForUpdate()->get();
            $row = ListMember::query()->lockForUpdate()->find($member->id);
            if ($row === null) {
                return null;
            }
            $status = $issued->emailSent ? ProviderInvitationStatus::Sent : ProviderInvitationStatus::LinkOnly;
            $stillWanted = $row->removed_at === null;
            $row->forceFill([
                'provider_invitation_id' => $issued->id,
                // A removed row never holds a working link, not even until the revoke lands.
                'provider_invitation_link' => $stillWanted ? $issued->link() : null,
                'provider_invitation_actor_id' => $inviter->id,
                'provider_invitation_status' => $status,
                'provider_invitation_error' => null,
                'provider_invitation_attempted_at' => now(),
            ])->save();

            // The address's other pending rows: this is now its only working invitation. Each
            // keeps its own inviter, who sees the new link only if they are the one who asked.
            foreach ($rows as $other) {
                if ($other->id === $row->id) {
                    continue;
                }
                $other->forceFill([
                    'provider_invitation_id' => $issued->id,
                    'provider_invitation_link' => $other->provider_invitation_actor_id === $inviter->id ? $issued->link() : null,
                    'provider_invitation_status' => $status,
                    'provider_invitation_error' => null,
                    'provider_invitation_attempted_at' => now(),
                ])->save();
            }

            return $stillWanted ? null : $row;
        });
    }

    /**
     * Resend the address's pending invitation when there is one, else create one. The newest
     * invitation any row of the address holds is the only one that can still be pending (a create
     * supersedes the ones before it), whichever list or inviter it was asked for.
     */
    private function issue(ListMember $member, string $actorSubject): IssuedInvitation
    {
        $invitationId = ListMember::query()
            ->where('email', $member->email)
            ->whereNull('user_id')
            ->max('provider_invitation_id');
        if ($invitationId !== null) {
            try {
                return $this->invitations->resend($actorSubject, (int) $invitationId);
            } catch (ApplicationInvitationNotFound|ApplicationInvitationConflict $gone) {
                // Revoked, accepted elsewhere, or unknown: a new invitation supersedes it.
                if ($gone->error === ApplicationInvitationError::ConcurrentInvitation) {
                    throw $gone;
                }
            }
        }

        return $this->invitations->create($actorSubject, $member->email);
    }

    /**
     * Rows still waiting for this address to sign up: not removed, no account bound.
     *
     * @return Builder<ListMember>
     */
    public static function pendingRowsOf(string $email): Builder
    {
        return ListMember::query()->where('email', $email)->whereNull('removed_at')->whereNull('user_id');
    }

    private function record(ListMember $member, ProviderInvitationStatus $status, string $error): void
    {
        $member->forceFill([
            'provider_invitation_status' => $status,
            'provider_invitation_error' => mb_substr($error, 0, 64),
            'provider_invitation_attempted_at' => now(),
        ])->save();
    }

    private static function occasionLabel(Occasion $occasion): string
    {
        return match ($occasion) {
            Occasion::Birthday => 'Birthday',
            Occasion::Christmas => 'Christmas',
            Occasion::Wedding => 'Wedding registry',
            Occasion::BabyShower => 'Baby shower',
            Occasion::MothersDay => "Mother's Day",
            Occasion::FathersDay => "Father's Day",
            Occasion::Anniversary => 'Anniversary',
            Occasion::Other => 'Wish list',
        };
    }
}
