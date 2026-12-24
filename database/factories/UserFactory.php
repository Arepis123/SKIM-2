<?php

namespace Database\Factories;

use App\Models\ApprovalFlowStep;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
            'role' => User::ROLE_STAFF,
            // Staff open every module unless a test says otherwise; Management none, until Super Admin tick some.
            'modules' => fn (array $attributes) => $attributes['role'] === User::ROLE_MANAGEMENT ? null : array_keys(User::MODULES),
        ];
    }

    /**
     * The CEO: Management whose position is CEO, who decide approval requests, and the approver of each CEO's step with
     * none yet (Configuration > Approval Steps).
     */
    public function ceo(): static
    {
        return $this->state(fn (array $attributes) => ['role' => User::ROLE_MANAGEMENT, 'rank' => 'ceo', 'modules' => null])
            ->afterCreating(fn (User $user) => ApprovalFlowStep::where('legacy_key', 'ceo_approved')->whereNull('approver_id')->update(['approver_id' => $user->id]));
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }
}
