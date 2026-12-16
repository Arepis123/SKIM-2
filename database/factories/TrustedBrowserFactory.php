<?php

namespace Database\Factories;

use App\Models\TrustedBrowser;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<TrustedBrowser>
 */
class TrustedBrowserFactory extends Factory
{
    /**
     * Define the model's default state: trusted a week ago, so for three weeks more.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'token_hash' => hash('sha256', Str::random(64)),
            'ip_address' => fake()->localIpv4(),
            'user_agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
            'last_used_at' => now()->subWeek(),
            'expires_at' => now()->subWeek()->addDays(TrustedBrowser::DAYS),
        ];
    }

    /** Its token, as the browser's cookie holds it. */
    public function withToken(string $token): static
    {
        return $this->state(fn (array $attributes) => ['token_hash' => hash('sha256', $token)]);
    }

    public function expired(): static
    {
        return $this->state(fn (array $attributes) => ['expires_at' => now()->subDay()]);
    }
}
