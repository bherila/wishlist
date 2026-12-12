<?php

namespace App\Domain\Lists;

use App\Models\Claim;
use App\Models\Gift;
use App\Models\ListMember;
use App\Models\User;
use App\Models\WishList;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** A recording reserves immediately. Only the giver may adopt it, only its author may withdraw it. */
final class GuestRecording
{
    /**
     * Called inside the write transaction, after the caller has established guest access.
     *
     * @param  array<string, mixed>  $input
     * @return array{User, string|null}
     */
    public static function recipient(User $actor, WishList $list, array $input): array
    {
        $data = Validator::make($input, [
            'on_behalf_of' => 'required|integer|min:1',
            'recording_note' => 'sometimes|nullable|string|max:500',
        ])->validate();
        $member = ListMember::query()->where('list_id', $list->id)->whereNull('removed_at')
            ->whereNotNull('joined_at')->where('role', MemberRole::Guest)->lockForUpdate()->find((int) $data['on_behalf_of']);
        $giver = $member?->user;
        if (! $giver || $giver->id === $actor->id || ! $giver->canLogin() || ! ListViewer::for($giver, $list)->isGuest()) {
            throw ValidationException::withMessages(['on_behalf_of' => 'Choose another guest who has joined this list.']);
        }

        $key = 'guest-recording:'.$actor->id;
        if (RateLimiter::tooManyAttempts($key, 15)) {
            throw ValidationException::withMessages(['on_behalf_of' => 'Please wait a minute before recording more gifts.']);
        }
        RateLimiter::hit($key, 60);

        return [$giver, isset($data['recording_note']) ? (string) $data['recording_note'] : null];
    }

    /** @return array<string, mixed> */
    public static function present(User $viewer, Claim|Gift $record): array
    {
        if ($record->recorded_by === null || ! in_array($viewer->id, [$record->recorded_by, $record->user_id], true)) {
            return [];
        }

        return ['recording' => [
            'id' => (string) $record->id,
            'by' => $record->recorder?->name ?? 'Former guest',
            'note' => $record->recording_note,
            'confirmed' => $record->confirmed_at !== null,
            'can_withdraw' => $record->recorded_by === $viewer->id && $record->confirmed_at === null,
        ]];
    }
}
