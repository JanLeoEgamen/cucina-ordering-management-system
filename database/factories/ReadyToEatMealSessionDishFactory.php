<?php

namespace Database\Factories;

use App\Models\Dish;
use App\Models\ReadyToEatMealSession;
use App\Models\ReadyToEatMealSessionDish;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\ReadyToEatMealSessionDish>
 */
class ReadyToEatMealSessionDishFactory extends Factory
{
    /**
     * The name of the factory's corresponding model.
     *
     * @var string
     */
    protected $model = ReadyToEatMealSessionDish::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'ready_to_eat_meal_session_id' => ReadyToEatMealSession::factory(),
            'dish_id' => Dish::factory(),
            'available_stock' => fake()->numberBetween(5, 50),
            'reserved_stock' => 0,
            'is_available' => true,
            'is_active' => true,
        ];
    }
}
