<?php

namespace App\Domain\Lists\Actions;

use App\Domain\Lists\ListViewer;
use App\Models\ListMember;
use App\Models\User;
use App\Models\WishList;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * invites.suggest: owners only. Distinct people who share any list with the inviter and are
 * not already on this one, matched by name or email prefix, at most 8, with how many lists
 * they share ("On 4 lists with you").
 */
final class SuggestInvitees
{
    public const LIMIT = 8;

    /**
     * The LIKE escape character, named in every pattern's ESCAPE clause. SQLite has no default
     * escape, so `_` and `%` in a query would act as wildcards; and a backslash would have to be
     * written differently in MySQL/MariaDB string literals, where it is itself an escape.
     * `!` reads the same in every dialect.
     */
    private const LIKE_ESCAPE = '!';

    /** Make `%`, `_` and the escape character match themselves in a LIKE pattern. */
    private static function escapeLike(string $value): string
    {
        return strtr($value, [
            self::LIKE_ESCAPE => self::LIKE_ESCAPE.self::LIKE_ESCAPE,
            '%' => self::LIKE_ESCAPE.'%',
            '_' => self::LIKE_ESCAPE.'_',
        ]);
    }

    /** @return list<string> */
    private function sharedTitles(User $actor, User $other): array
    {
        $mine = ListMember::query()->where('user_id', $actor->id)->whereNull('removed_at')->select('list_id');
        $theirs = ListMember::query()->where('user_id', $other->id)->whereNull('removed_at')->select('list_id');

        /** @var list<string> */
        return WishList::query()->whereIn('id', $mine)->whereIn('id', $theirs)
            ->orderByDesc('event_date')->limit(3)->pluck('title')->values()->all();
    }

    /**
     * @param  array<string, mixed>  $input  query?
     * @return array<int, array{user_id: int, name: string, email: string, shared_list_count: int, shared_list_titles: list<string>}>
     */
    public function handle(User $actor, WishList $list, array $input = []): array
    {
        ListViewer::for($actor, $list)->mustOwn();
        $data = Validator::make($input, ['query' => 'sometimes|nullable|string|max:100'])->validate();
        $query = mb_strtolower(trim((string) ($data['query'] ?? '')));

        $myLists = ListMember::query()->where('user_id', $actor->id)->whereNull('removed_at')->select('list_id');
        $onThisList = ListMember::query()->where('list_id', $list->id)->whereNull('removed_at')->whereNotNull('user_id')->select('user_id');

        $rows = ListMember::query()
            ->selectRaw('user_id, count(distinct list_id) as shared_lists_count')
            ->whereIn('list_id', $myLists)
            ->whereNull('removed_at')
            ->whereNotNull('user_id')
            ->where('user_id', '!=', $actor->id)
            ->whereNotIn('user_id', $onThisList)
            ->groupBy('user_id')
            ->get();

        $counts = $rows->mapWithKeys(fn (ListMember $row): array => [(int) $row->user_id => (int) $row->getAttribute('shared_lists_count')]);
        if ($counts->isEmpty()) {
            return [];
        }

        $pendingEmails = ListMember::query()->where('list_id', $list->id)->whereNull('removed_at')->pluck('email');
        $escaped = self::escapeLike($query);
        $like = "like ? escape '".self::LIKE_ESCAPE."'";

        return User::query()
            ->whereIn('id', $counts->keys())
            ->whereNotIn(DB::raw('lower(email)'), $pendingEmails)
            ->when($query !== '', fn ($q) => $q->where(function ($q) use ($escaped, $like): void {
                $q->whereRaw("lower(name) {$like}", [$escaped.'%'])
                    ->orWhereRaw("lower(name) {$like}", ['% '.$escaped.'%'])
                    ->orWhereRaw("lower(email) {$like}", [$escaped.'%']);
            }))
            ->get()
            ->sortBy([fn (User $a, User $b): int => $counts[$b->id] <=> $counts[$a->id], fn (User $a, User $b): int => strcmp($a->name, $b->name)])
            ->take(self::LIMIT)
            ->map(fn (User $user): array => [
                'user_id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'shared_list_count' => (int) $counts[$user->id],
                'shared_list_titles' => $this->sharedTitles($actor, $user),
            ])
            ->values()
            ->all();
    }
}
