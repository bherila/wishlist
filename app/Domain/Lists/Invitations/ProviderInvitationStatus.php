<?php

namespace App\Domain\Lists\Invitations;

/** How the last request to the identity provider for a pending member's invitation went (`list_members.provider_invitation_status`). */
enum ProviderInvitationStatus: string
{
    /** The provider created it and accepted its email for delivery. */
    case Sent = 'sent';
    /** Created, but the provider's email was not sent: the inviter shares the link. */
    case LinkOnly = 'link_only';
    /** The provider was unavailable or busy; the queue tries again. */
    case Retrying = 'retrying';
    /** Not created. `provider_invitation_error` says why; a resend tries again. */
    case Failed = 'failed';
}
