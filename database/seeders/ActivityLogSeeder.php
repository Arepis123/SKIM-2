<?php

namespace Database\Seeders;

use App\Models\ActivityLog;
use App\Models\Contractor;
use App\Models\LocalTransfer;
use App\Models\User;
use App\Models\Worker;
use Illuminate\Database\Seeder;

/**
 * Two weeks of activity by the demo users, so Super Admin > Activity Logs and each user's page have something to show:
 * changes to workers, contractors and transfers, exports and downloads, a user's access changed, and a contractor
 * suspended by SKIM's nightly job. Real use starts the log afresh.
 */
class ActivityLogSeeder extends Seeder
{
    public function run(): void
    {
        $users = User::pluck('id', 'email');
        $by = fn (string $email) => ['user_id' => $users[$email] ?? null, 'user_name' => User::find($users[$email] ?? 0)?->name ?? ActivityLog::SKIM];
        $about = fn ($record) => ['subject_type' => $record->getMorphClass(), 'subject_id' => $record->id, 'subject_name' => $record->name ?? $record->reference_no];
        $day = fn (int $daysAgo, int $hour) => now()->subDays($daysAgo)->setTime($hour, random_int(0, 59));

        $workers = Worker::inRandomOrder()->limit(4)->get();
        $contractors = Contractor::inRandomOrder()->limit(2)->get();
        $transfer = LocalTransfer::latest('id')->first();
        $aida = User::where('email', 'aida.kamaruddin@example.com')->first();

        $entries = [
            [$by('aida.kamaruddin@example.com') + $about($workers[0]), 'updated', ['permit_expires_at' => [today()->addMonths(2)->toDateString(), today()->addMonths(14)->toDateString()]], $day(13, 9)],
            [$by('aida.kamaruddin@example.com') + $about($workers[1]), 'updated', ['status' => ['active', 'inactive'], 'substatus' => [null, 'Runaway']], $day(12, 11)],
            [$by('aida.kamaruddin@example.com'), 'exported', 'Workers list: 120 workers (CSV)', $day(11, 15)],
            [$by('chong.meiling@example.com') + $about($contractors[0]), 'updated', ['phone' => ['+60123456789', '+60129876543']], $day(10, 10)],
            [$by('chong.meiling@example.com') + $about($workers[2]), 'downloaded', 'Document: PLKS.pdf', $day(9, 14)],
            [$by('lim.siewpeng@example.com') + ($transfer ? $about($transfer) : []), 'updated', ['approval_step' => ['hou_verified', 'ceo_approved']], $day(8, 9)],
            [['user_id' => null, 'user_name' => ActivityLog::SKIM] + $about($contractors[1]), 'updated', ['status' => ['active', 'suspended']], $day(7, 0)],
            [$by('test@example.com') + ($aida ? $about($aida) : []), 'updated', ['view_only_modules' => [null, '["renewal"]']], $day(6, 16)],
            [$by('faizal.rahim@example.com') + $about($workers[3]), 'created', ['name' => [null, $workers[3]->name], 'passport_no' => [null, $workers[3]->passport_no]], $day(5, 10)],
            [$by('test@example.com'), 'exported', 'Access overview: 7 users (CSV)', $day(3, 11)],
            [$by('aida.kamaruddin@example.com') + $about($workers[0]), 'updated', ['passport_expires_at' => [today()->addMonth()->toDateString(), today()->addYears(5)->toDateString()]], $day(1, 9)],
        ];

        foreach ($entries as [$who, $action, $what, $when]) {
            ActivityLog::factory()->create($who + [
                'action' => $action,
                'module' => ActivityLog::moduleOfType($who['subject_type'] ?? null)
                    ?? (is_string($what) && str_starts_with($what, 'Workers list') ? 'labour' : 'users'),
                'subject_type' => $who['subject_type'] ?? null,
                'subject_id' => $who['subject_id'] ?? null,
                'subject_name' => $who['subject_name'] ?? null,
                'fields' => is_array($what) ? $what : null,
                'description' => is_string($what) ? $what : null,
                'ip_address' => $who['user_id'] ? fake()->localIpv4() : null,
                'occurred_at' => $when,
            ]);
        }
    }
}
