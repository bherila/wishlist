<?php

namespace Database\Factories;

use App\Domain\Lists\Emails;
use App\Domain\Lists\MemberRole;
use App\Models\ListMember;
use App\Models\User;
use App\Models\WishList;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ListMember>
 */
class ListMemberFactory extends Factory
{
    protected $model = ListMember::class;

    public function definition(): array
    {
        return [
            'list_id' => WishList::factory(),
            'user_id' => null,
            'email' => Emails::normalize(fake()->unique()->safeEmail()),
            'role' => MemberRole::Guest,
            'invited_at' => now(),
            'joined_at' => null,
        ];
    }

    /** A joined member bound to the user. */
    public function forUser(User $user): static
    {
        return $this->state(fn (): array => [
            'user_id' => $user->id,
            'email' => Emails::normalize($user->email),
            'joined_at' => now(),
        ]);
    }

    public function owner(): static
    {
        return $this->state(fn (): array => ['role' => MemberRole::Owner]);
    }

    public function guest(): static
    {
        return $this->state(fn (): array => ['role' => MemberRole::Guest]);
    }
}
