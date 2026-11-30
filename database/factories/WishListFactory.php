<?php

namespace Database\Factories;

use App\Domain\Lists\Emails;
use App\Domain\Lists\MemberRole;
use App\Domain\Lists\Occasion;
use App\Models\ListMember;
use App\Models\User;
use App\Models\WishList;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WishList>
 */
class WishListFactory extends Factory
{
    protected $model = WishList::class;

    public function definition(): array
    {
        return [
            'title' => fake()->words(3, true),
            'occasion' => fake()->randomElement(Occasion::cases()),
            'event_date' => fake()->optional()->dateTimeBetween('+1 week', '+1 year'),
            'description' => fake()->optional()->sentence(),
            'linked_url' => null,
        ];
    }

    /** A list owned by the given user (joined owner member row). */
    public function ownedBy(User $user): static
    {
        return $this->afterCreating(function (WishList $list) use ($user): void {
            ListMember::query()->create([
                'list_id' => $list->id,
                'user_id' => $user->id,
                'email' => Emails::normalize($user->email),
                'role' => MemberRole::Owner,
                'invited_at' => now(),
                'joined_at' => now(),
            ]);
        });
    }
}
