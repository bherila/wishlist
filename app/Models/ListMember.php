<?php

namespace App\Models;

use App\Domain\Lists\Invitations\ProviderInvitationStatus;
use App\Domain\Lists\MemberRole;
use Database\Factories\ListMemberFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $list_id
 * @property int|null $user_id
 * @property string $email
 * @property MemberRole $role
 * @property int|null $invited_by_id
 * @property Carbon|null $invited_at
 * @property Carbon|null $joined_at
 * @property Carbon|null $removed_at
 * @property int|null $provider_invitation_id
 * @property string|null $provider_invitation_link a bearer credential: never log it or return it to an agent
 * @property int|null $provider_invitation_actor_id who asked for the invitation the link belongs to
 * @property ProviderInvitationStatus|null $provider_invitation_status
 * @property string|null $provider_invitation_error
 * @property Carbon|null $provider_invitation_attempted_at
 * @property-read WishList $list
 * @property-read User|null $user
 * @property-read User|null $invitedBy
 */
class ListMember extends Model
{
    /** @use HasFactory<ListMemberFactory> */
    use HasFactory;

    protected $fillable = ['list_id', 'user_id', 'email', 'role', 'invited_by_id', 'invited_at', 'joined_at', 'removed_at'];

    /** The provider's acceptance link is a credential for the inviter alone (docs/IDENTITY.md). */
    protected $hidden = ['provider_invitation_link'];

    protected function casts(): array
    {
        return [
            'role' => MemberRole::class,
            'invited_at' => 'datetime',
            'joined_at' => 'datetime',
            'removed_at' => 'datetime',
            'provider_invitation_link' => 'encrypted',
            'provider_invitation_status' => ProviderInvitationStatus::class,
            'provider_invitation_attempted_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<WishList, $this> */
    public function list(): BelongsTo
    {
        return $this->belongsTo(WishList::class, 'list_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function invitedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by_id');
    }

    public function isOwner(): bool
    {
        return $this->role === MemberRole::Owner;
    }

    public function isActive(): bool
    {
        return $this->removed_at === null;
    }

    /** `pending_signup` (no account bound yet), `invited` (bound, never opened the list) or `joined`. */
    public function status(): string
    {
        return match (true) {
            $this->removed_at !== null => 'removed',
            $this->joined_at !== null => 'joined',
            $this->user_id !== null => 'invited',
            default => 'pending_signup',
        };
    }
}
