<?php

namespace Database\Factories;

use App\Models\Recruiter;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Recruiter>
 */
class RecruiterFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->company().' Manpower',
            'country' => 'Indonesia',
            'is_active' => true,
        ];
    }

    /** Hidden from new choices. */
    public function hidden(): static
    {
        return $this->state(['is_active' => false]);
    }
}
