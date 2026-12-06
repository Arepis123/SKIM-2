<?php

namespace App\Console\Commands;

use App\Models\Contractor;
use App\Models\LeaveApplication;
use App\Models\User;
use App\Models\Worker;
use App\Notifications\SystemAlert;
use Illuminate\Console\Command;

/**
 * Daily alerts from SKIM to staff about records that need attention. Each alert links to the list,
 * already filtered. An alert goes out at most once a day per user.
 */
class SendSystemAlerts extends Command
{
    protected $signature = 'skim:alerts';

    protected $description = 'Alert staff to expiring permits and passports, workers not back from leave, and expiring contractor memberships';

    public function handle(): int
    {
        $from = today()->toDateString();
        $to = today()->addDays(60)->toDateString();
        $count = fn (int $n, string $word) => $n.' '.str($word)->plural($n);

        $workers = Worker::where('status', 'active')
            ->where(fn ($q) => $q->whereBetween('permit_expires_at', [$from, $to])->orWhereBetween('passport_expires_at', [$from, $to]))
            ->count();
        $overdue = LeaveApplication::where('status', 'approved')->whereNull('returned_at')->where('return_by', '<', $from)->count();
        $contractors = Contractor::where(fn ($q) => $q->whereBetween('membership_expires_at', [$from, $to])->orWhereBetween('cidb_expires_at', [$from, $to]))->count();

        $alerts = array_filter([
            $overdue ? new SystemAlert(
                key: 'leave-overdue:'.$from,
                title: $count($overdue, 'worker').' not back from leave',
                text: "Their return date has passed and no return is recorded. Check with the contractor, then mark each worker as returned or change the worker's status.",
                url: route('labour.leave', ['status' => 'overdue']),
                action: 'View leave not returned',
                color: 'red',
            ) : null,
            $workers ? new SystemAlert(
                key: 'workers-expiring:'.$from,
                title: $count($workers, 'worker').': work permit or passport expires within 60 days',
                text: "Active workers whose work permit (PLKS) or passport expires in the next 60 days. Remind the contractors to renew them in time.",
                url: route('labour.workers', ['status' => 'active', 'expiring' => 1]),
                action: 'View workers',
            ) : null,
            $contractors ? new SystemAlert(
                key: 'contractors-expiring:'.$from,
                title: $count($contractors, 'contractor').': membership or CIDB expires within 60 days',
                text: 'Contractors whose CLAB membership or CIDB registration expires in the next 60 days. Send a renewal reminder from the contractor\'s Membership tab.',
                url: route('contractors.index', ['expiring' => 1]),
                action: 'View contractors',
            ) : null,
        ]);

        // Staff (and Super Admin) act on these; Management see the Dashboard.
        $staff = User::where('role', '!=', User::ROLE_MANAGEMENT)->get();
        $sent = 0;
        foreach ($alerts as $alert) {
            foreach ($staff as $user) {
                if (! $user->notifications()->where('data->key', $alert->key)->exists()) {
                    $user->notify($alert);
                    $sent++;
                }
            }
        }

        $this->info("Sent {$sent} ".str('alert')->plural($sent).'.');

        return self::SUCCESS;
    }
}
