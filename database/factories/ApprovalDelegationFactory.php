<?php

namespace Database\Factories;

use App\Models\ApprovalDelegation;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * An approver away from today for a week, set by themselves.
 *
 * @extends Factory<ApprovalDelegation>
 */
class ApprovalDelegationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'approver_id' => User::factory(),
            'approver_name' => fn (array $attributes) => User::find($attributes['approver_id'])->name,
            'stand_in_id' => User::factory(),
            'stand_in_name' => fn (array $attributes) => User::find($attributes['stand_in_id'])->name,
            'starts_on' => today()->toDateString(),
            'ends_on' => today()->addDays(6)->toDateString(),
            'reason' => 'Annual leave',
            'set_by_id' => fn (array $attributes) => $attributes['approver_id'],
            'set_by_name' => fn (array $attributes) => $attributes['approver_name'],
        ];
    }
}
