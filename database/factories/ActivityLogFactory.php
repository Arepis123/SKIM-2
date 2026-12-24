<?php

namespace Database\Factories;

use App\Models\ActivityLog;
use App\Models\User;
use App\Models\Worker;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ActivityLog>
 */
class ActivityLogFactory extends Factory
{
    /**
     * Define the model's default state: a user changed a worker's status, in the last month.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'user_name' => fn (array $attributes) => User::find($attributes['user_id'])?->name ?? ActivityLog::SKIM,
            'action' => 'updated',
            'module' => 'labour',
            'subject_type' => (new Worker)->getMorphClass(),
            'subject_id' => fake()->numberBetween(1, 500),
            'subject_name' => fake()->name().' ('.fake()->bothify('?#######').')',
            'fields' => ['status' => ['active', 'inactive']],
            'ip_address' => fake()->localIpv4(),
            'occurred_at' => fake()->dateTimeBetween('-1 month'),
        ];
    }

    /** Done by SKIM itself: a nightly job. */
    public function bySkim(): static
    {
        return $this->state(fn (array $attributes) => ['user_id' => null, 'user_name' => ActivityLog::SKIM, 'ip_address' => null]);
    }

    /** Done by a Super Admin: marked as theirs, and kept for good. */
    public function bySuperAdmin(): static
    {
        return $this->state(fn (array $attributes) => [
            'user_id' => User::factory()->state(['role' => User::ROLE_SUPER_ADMIN, 'modules' => null]),
            'by_super_admin' => true,
        ]);
    }

    /** A list exported to a file, from $module. */
    public function exported(string $description = 'Workers list (CSV)', string $module = 'labour'): static
    {
        return $this->state(fn (array $attributes) => [
            'action' => 'exported', 'module' => $module, 'subject_type' => null, 'subject_id' => null, 'subject_name' => null, 'fields' => null, 'description' => $description,
        ]);
    }
}
