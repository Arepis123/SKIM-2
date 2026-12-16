<?php

namespace Database\Factories;

use App\Models\ListOption;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ListOption>
 */
class ListOptionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'list' => 'nationalities',
            'value' => fake()->unique()->country(),
            'sort_order' => fake()->numberBetween(100, 999),
            'is_active' => true,
        ];
    }

    /** Hidden from new choices. */
    public function hidden(): static
    {
        return $this->state(['is_active' => false]);
    }
}
