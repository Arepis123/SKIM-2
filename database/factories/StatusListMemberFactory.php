<?php

namespace Database\Factories;

use App\Models\StatusListMember;
use App\Models\User;
use App\Support\StatusLists;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StatusListMember>
 */
class StatusListMemberFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'list_key' => fake()->randomElement(array_keys(StatusLists::LISTS)),
            'user_id' => User::factory(),
        ];
    }
}
