<?php

namespace Database\Factories;

use App\Models\Item;
use App\Models\ItemFollower;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ItemFollower>
 */
class ItemFollowerFactory extends Factory
{
    protected $model = ItemFollower::class;

    public function definition(): array
    {
        return [
            'item_id' => Item::factory(),
            'user_id' => User::factory(),
            'muted_at' => null,
        ];
    }
}
