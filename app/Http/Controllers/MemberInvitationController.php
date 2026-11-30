<?php

namespace App\Http\Controllers;

use App\Domain\Lists\Invitations\ProviderInvitationStatus;
use App\Domain\Lists\ListViewer;
use App\Models\ListMember;
use App\Models\User;
use App\Models\WishList;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * How a pending member's provider invitation went, for the list's owners, and its acceptance
 * link for the one person whose request produced it (docs/IDENTITY.md: the link is a bearer
 * credential for the inviter alone). Session-authenticated web only: it is deliberately not an
 * API operation, so no agent token can read the link.
 */
final class MemberInvitationController extends Controller
{
    /** Errors a resend may fix: the provider was down, busy or rate limited. */
    private const RETRYABLE = [
        ApplicationInvitationError::Unavailable,
        ApplicationInvitationError::MailUnavailable,
        ApplicationInvitationError::ReplayStorageUnavailable,
        ApplicationInvitationError::InvalidResponse,
        ApplicationInvitationError::RateLimited,
        ApplicationInvitationError::ConcurrentInvitation,
    ];

    public function show(Request $request, string $list, string $member): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $wishList = WishList::query()->findOrFail($list);
        ListViewer::for($user, $wishList)->mustOwn();
        $row = ListMember::query()->where('list_id', $wishList->id)->whereKey((int) $member)->whereNull('removed_at')->firstOrFail();

        $pending = $row->user_id === null;
        $status = $row->provider_invitation_status;
        $error = $row->provider_invitation_error === null ? null : ApplicationInvitationError::tryFrom($row->provider_invitation_error);

        return response()->json([
            'member_id' => $row->id,
            'status' => $row->status(),
            'delivery' => $pending ? $status?->value : null,
            'retryable' => $pending && in_array($status, [ProviderInvitationStatus::Retrying, ProviderInvitationStatus::Failed], true)
                && ($status === ProviderInvitationStatus::Retrying || in_array($error, self::RETRYABLE, true)),
            'link' => $pending && $row->provider_invitation_actor_id === $user->id ? $row->provider_invitation_link : null,
        ])->header('Cache-Control', 'no-store');
    }
}
