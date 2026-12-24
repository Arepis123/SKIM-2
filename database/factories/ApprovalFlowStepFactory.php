<?php

namespace Database\Factories;

use App\Models\ApprovalFlow;
use App\Models\ApprovalFlowStep;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ApprovalFlowStep>
 */
class ApprovalFlowStepFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'approval_flow_id' => ApprovalFlow::factory(),
            'sort' => 1,
            'name' => 'Verified by '.fake()->jobTitle(),
        ];
    }
}
