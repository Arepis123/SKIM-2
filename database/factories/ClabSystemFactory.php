<?php

namespace Database\Factories;

use App\Models\ClabSystem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ClabSystem>
 */
class ClabSystemFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'e-'.ucfirst(fake()->unique()->word()),
            'description' => fake()->sentence(),
            'screenshot' => 'images/systems/e-salary.jpg',
            'is_skim' => false,
            'is_visible' => true,
            'sort_order' => fake()->numberBetween(100, 999),
        ];
    }

    /** Not shown on the sign-in page. */
    public function hidden(): static
    {
        return $this->state(['is_visible' => false]);
    }
}
