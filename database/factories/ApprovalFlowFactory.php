<?php

namespace Database\Factories;

use App\Models\ApprovalFlow;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ApprovalFlow>
 */
class ApprovalFlowFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'type' => 'test_'.fake()->unique()->lexify('??????'),
            'can_reject' => false,
        ];
    }
}
