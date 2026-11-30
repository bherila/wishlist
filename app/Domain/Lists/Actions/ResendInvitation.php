<?php

namespace App\Domain\Lists\Actions;

use App\Domain\Lists\Events\InvitationRequested;
use App\Domain\Lists\InvitationLimits;
use App\Domain\Lists\ListEventType;
use App\Domain\Lists\ListViewer;
use App\Domain\Lists\Projections\Projections;
use App\Models\ListEvent;
use App\Models\ListMember;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

/** members.resend: owners only, for a member who has not joined yet. Rate limited like invite. */
final class ResendInvitation
{
    /** @return array<string, mixed> */
    public function handle(User $actor, ListMember $member): array
    {
        $list = $member->list;
        $viewer = ListViewer::for($actor, $list)->mustOwn();
        if ($member->removed_at !== null) {
            throw (new ModelNotFoundException)->setModel(ListMember::class, [$member->id]);
        }
        if ($member->joined_at !== null) {
            throw ValidationException::withMessages(['member' => 'They have already joined.']);
        }

        InvitationLimits::hit($actor, $list);

        $member->invited_at = now();
        $member->save();
        ListEvent::record(ListEventType::InvitationResent, $list->id, $actor, memberId: $member->id);

        InvitationRequested::dispatch($member, $list, $actor, true);

        return Projections::for($viewer)->member($member->load('user'));
    }
}
