<?php

namespace Database\Factories;

use App\Models\Item;
use App\Models\WishList;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Item>
 */
class ItemFactory extends Factory
{
    protected $model = Item::class;

    public function definition(): array
    {
        return [
            'list_id' => WishList::factory(),
            'name' => fake()->words(2, true),
            'url' => 'https://shop.example.test/'.fake()->slug(),
            'price_estimate_cents' => fake()->numberBetween(500, 20000),
            'currency' => 'USD',
            'notes' => fake()->optional()->sentence(),
            'quantity' => 1,
            'position' => 0,
        ];
    }
}
