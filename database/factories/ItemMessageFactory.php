<?php

namespace Database\Factories;

use App\Domain\Lists\MessageAudience;
use App\Domain\Lists\MessageSource;
use App\Models\Item;
use App\Models\ItemMessage;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Bypasses PostMessage's audience rules: for seeding tests only.
 *
 * @extends Factory<ItemMessage>
 */
class ItemMessageFactory extends Factory
{
    protected $model = ItemMessage::class;

    public function definition(): array
    {
        return [
            'item_id' => Item::factory(),
            'author_id' => User::factory(),
            'audience' => MessageAudience::Guests,
            'body' => fake()->sentence(),
            'source' => MessageSource::Web,
        ];
    }

    public function everyone(): static
    {
        return $this->state(fn (): array => ['audience' => MessageAudience::Everyone]);
    }
}
