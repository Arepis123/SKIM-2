<?php

namespace Database\Seeders;

use App\Models\SignIn;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Sign-ins for the demo users over the past weeks, with a wrong password or two, so Super Admin > Users shows when each
 * last signed in. One officer last signed in four months ago, to show the "Not signed in for 90 days" filter.
 */
class SignInSeeder extends Seeder
{
    public function run(): void
    {
        foreach (User::whereNotNull('email_verified_at')->whereNull('deactivated_at')->get() as $user) {
            $dormant = $user->email === 'faizal.rahim@example.com';
            $last = $dormant ? now()->subMonths(4)->setTime(9, 12) : now()->subHours(random_int(1, 72));

            SignIn::factory()->for($user)->count(6)->sequence(fn ($sequence) => [
                'attempted_at' => $last->copy()->subDays(($sequence->index + 1) * 4)->setTime(random_int(8, 17), random_int(0, 59)),
            ])->create();
            SignIn::factory()->for($user)->wrongPassword()->create(['attempted_at' => $last->copy()->subMinute()]);
            SignIn::factory()->for($user)->create(['attempted_at' => $last]);

            $user->forceFill(['last_signed_in_at' => $last])->saveQuietly();
        }
    }
}
