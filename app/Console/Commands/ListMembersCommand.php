<?php

namespace App\Console\Commands;

use App\Domain\Lists\Actions\ChangeMemberRole;
use App\Domain\Lists\Actions\InviteMembers;
use App\Domain\Lists\Actions\ListMembers;
use App\Domain\Lists\AdminSetup;
use App\Domain\Lists\Emails;
use App\Domain\Lists\MemberRole;
use App\Models\ListMember;
use App\Models\User;
use App\Models\WishList;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

/**
 * The server operator's way to manage a list's members, for when no agent or browser is at
 * hand. It acts as the list's owner and runs the same domain Actions, in the same audited
 * transaction (AdminSetup), as admin.members.list / invite / update over REST and MCP.
 */
class ListMembersCommand extends Command
{
    protected $signature = 'lists:members
        {list : The list id}
        {action=show : show, invite, or role}
        {emails?* : invite: the addresses to invite; role: the member\'s address}
        {--role= : invite: guest (default) or owner; role: the new role}
        {--note= : invite: a note for the invitation email}
        {--admin= : The administrator\'s email, recorded in the audit (default: recorded as a console run)}';

    protected $description = 'Show a list\'s members, invite people, or change a member\'s role, as the list\'s owner';

    public function handle(ListMembers $members, InviteMembers $invite, ChangeMemberRole $changeRole): int
    {
        $list = WishList::query()->find((string) $this->argument('list'));
        $owner = $list?->owners()->whereNotNull('user_id')->orderBy('id')->first()?->user;
        if ($list === null || $owner === null) {
            $this->error('No list with that id, or it has no owner with an account.');

            return self::FAILURE;
        }
        $admin = null;
        if (is_string($this->option('admin'))) {
            $admin = User::query()->whereRaw('lower(email) = ?', [Emails::normalize($this->option('admin'))])->first();
            if ($admin === null) {
                $this->error('No account with the --admin address.');

                return self::FAILURE;
            }
        }
        /** @var list<string> $emails */
        $emails = array_values((array) $this->argument('emails'));

        try {
            return match ($this->argument('action')) {
                'show' => $this->show($members->handle($owner, $list), $list),
                'invite' => $this->invite($admin, $owner, $list, $emails, $invite),
                'role' => $this->changeRole($admin, $owner, $list, $emails, $changeRole),
                default => $this->usage(),
            };
        } catch (ValidationException $exception) {
            $this->error((string) collect($exception->errors())->flatten()->first());

            return self::FAILURE;
        }
    }

    /** @param array<int, array<string, mixed>> $rows */
    private function show(array $rows, WishList $list): int
    {
        $this->info($list->title);
        $this->table(['id', 'name', 'email', 'role', 'status'], array_map(
            static fn (array $row): array => [$row['id'], $row['name'] ?? '', $row['email'] ?? '', $row['role'], $row['status']], $rows));

        return self::SUCCESS;
    }

    /** @param list<string> $emails */
    private function invite(?User $admin, User $owner, WishList $list, array $emails, InviteMembers $invite): int
    {
        if ($emails === []) {
            return $this->usage();
        }
        $role = MemberRole::tryFrom((string) ($this->option('role') ?? MemberRole::Guest->value)) ?? throw ValidationException::withMessages(['role' => 'The role is guest or owner.']);
        $note = is_string($this->option('note')) ? $this->option('note') : null;

        $result = AdminSetup::run($admin, $owner, $list->id, 'members.invite',
            fn (): array => $invite->handle($owner, $list, $emails, $note, $role),
            audit: static fn (array $result): bool => $result['members'] !== [], via: $admin === null ? 'console' : null);

        foreach ($result['members'] as $member) {
            $this->line(sprintf('invited %s as %s', $member['email'] ?? $member['name'], $member['role']));
        }
        foreach ($result['failed'] as $failed) {
            $this->warn(sprintf('not invited %s: %s', $failed['email'], $failed['message']));
        }

        return $result['members'] === [] ? self::FAILURE : self::SUCCESS;
    }

    /** @param list<string> $emails */
    private function changeRole(?User $admin, User $owner, WishList $list, array $emails, ChangeMemberRole $changeRole): int
    {
        if (count($emails) !== 1 || ! is_string($this->option('role'))) {
            return $this->usage();
        }
        $email = Emails::normalize($emails[0]);
        $member = ListMember::query()->where('list_id', $list->id)->whereNull('removed_at')
            ->where(fn ($query) => $query->where('email', $email)->orWhereHas('user', fn ($users) => $users->whereRaw('lower(email) = ?', [$email])))
            ->first();
        if ($member === null) {
            $this->error('Nobody with that address is on this list.');

            return self::FAILURE;
        }

        $result = AdminSetup::run($admin, $owner, $list->id, 'members.update',
            fn (): array => $changeRole->handle($owner, $member, ['role' => $this->option('role')]), via: $admin === null ? 'console' : null);
        $this->line(sprintf('%s is now %s', $result['email'] ?? $result['name'], $result['role']));

        return self::SUCCESS;
    }

    private function usage(): int
    {
        $this->error('Usage: lists:members {list} [show] | invite <email>... [--role=owner] [--note=...] | role <email> --role=guest|owner');

        return self::INVALID;
    }
}
