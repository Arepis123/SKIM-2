<?php

namespace Database\Factories;

use App\Models\SignIn;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SignIn>
 */
class SignInFactory extends Factory
{
    /** Browsers CLAB's staff use, as their user agents say. */
    private const AGENTS = [
        'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
        'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 Edg/131.0.0.0',
        'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Safari/605.1.15',
        'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1',
        'Mozilla/5.0 (Linux; Android 14; SM-A546E) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36',
    ];

    /**
     * Define the model's default state: a sign-in with the password, in the last month.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'outcome' => 'password',
            'ip_address' => fake()->localIpv4(),
            'user_agent' => fake()->randomElement(self::AGENTS),
            'attempted_at' => fake()->dateTimeBetween('-1 month'),
        ];
    }

    public function wrongPassword(): static
    {
        return $this->state(fn (array $attributes) => ['outcome' => 'wrong_password']);
    }
}
