<?php

namespace App\Domain\Lists\Actions;

use App\Domain\Lists\MemberRole;
use App\Models\User;
use App\Models\WishList;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Validation\ValidationException;

/**
 * members.invite and admin.members.invite: several addresses, each reported. InviteMember
 * takes one address; an address it refuses is listed under `failed` with a machine-readable
 * `code` (already_member, invalid, rate_limited) and the rest still go out. The rate limit
 * stops the loop: the addresses not yet tried are listed as rate_limited, so the caller can
 * tell what was invited and what to retry tomorrow.
 *
 * The inviter is always an owner of the list: for admin.members.invite, the owner the
 * administrator acts for, so the invitation, its limits and the provider sign-up are theirs.
 */
final class InviteMembers
{
    public function __construct(private readonly InviteMember $invite) {}

    /**
     * @param  list<string>  $emails  each invited with $role: a guest, or a co-owner
     * @return array{members: list<array<string, mixed>>, failed: list<array{email: string, code: string, message: string}>}
     */
    public function handle(User $inviter, WishList $list, array $emails, ?string $note, MemberRole $role = MemberRole::Guest): array
    {
        $members = [];
        $failed = [];
        $emails = array_values(array_unique($emails));
        foreach ($emails as $index => $email) {
            try {
                $members[] = $this->invite->handle($inviter, $list, ['email' => $email, 'note' => $note, 'role' => $role->value]);
            } catch (ValidationException $exception) {
                $message = (string) collect($exception->errors())->flatten()->first();
                $failed[] = ['email' => $email, 'code' => str_contains($message, 'already on this list') ? 'already_member' : 'invalid', 'message' => $message];
            } catch (ThrottleRequestsException $exception) {
                foreach (array_slice($emails, $index) as $untried) {
                    $failed[] = ['email' => $untried, 'code' => 'rate_limited', 'message' => $exception->getMessage()];
                }
                break;
            }
        }

        return ['members' => $members, 'failed' => $failed];
    }
}
