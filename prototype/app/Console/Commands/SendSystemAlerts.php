<?php

namespace App\Console\Commands;

use App\Models\Contractor;
use App\Models\LeaveApplication;
use App\Models\LocalTransfer;
use App\Models\User;
use App\Models\VdrBatch;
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

    protected $description = 'Alert staff to expiring permits and passports, workers not back from leave, outsourced workers due back to CLAB, and expiring contractor memberships';

    public function handle(): int
    {
        $from = today()->toDateString();
        $count = fn (int $n, string $word) => $n.' '.str($word)->plural($n);

        $workers = Worker::where('workers.status', 'active')->expiringSoon()->count();
        $overdue = LeaveApplication::notReturned()->count();
        $dueBack = LocalTransfer::dueBackToClab()->pluck('contract_ends_at');
        $dueBackOverdue = $dueBack->filter(fn ($end) => $end->isPast())->count();
        $vdrDueBack = VdrBatch::dueBackToClab()->pluck('contract_ends_at');
        $vdrDueBackOverdue = $vdrDueBack->filter(fn ($end) => $end->isPast())->count();
        $contractors = Contractor::expiringSoon()->count();

        $alerts = array_filter([
            $overdue ? new SystemAlert(
                key: 'leave-overdue:'.$from,
                title: $count($overdue, 'worker').' not back from leave',
                text: "Their return date has passed and no return is recorded. Check with the contractor, then mark each worker as returned or change the worker's status.",
                url: route('labour.leave', ['status' => 'overdue']),
                action: 'View leave not returned',
                color: 'red',
            ) : null,
            $dueBack->isNotEmpty() ? new SystemAlert(
                key: 'outsource-due-back:'.$from,
                title: $count($dueBack->count(), 'outsource transfer').' due back to CLAB'.($dueBackOverdue ? ", {$dueBackOverdue} overdue" : ''),
                text: 'The contracts for these outsourced workers end within 60 days or have ended. Arrange with the contractors for the workers to return to CLAB.',
                url: route('local-transfers.index', ['due_back' => 1]),
                action: 'View transfers',
                color: $dueBackOverdue ? 'red' : 'amber',
            ) : null,
            $vdrDueBack->isNotEmpty() ? new SystemAlert(
                key: 'vdr-outsource-due-back:'.$from,
                title: $count($vdrDueBack->count(), 'outsource VDR batch').' due back to CLAB'.($vdrDueBackOverdue ? ", {$vdrDueBackOverdue} overdue" : ''),
                text: 'The contracts for these outsourced workers, brought in by VDR, end within 60 days or have ended. Arrange with the contractors for the workers to return to CLAB.',
                url: route('vdr.workorders.index', ['due_back' => 1]),
                action: 'View workorders',
                color: $vdrDueBackOverdue ? 'red' : 'amber',
            ) : null,
            $workers ? new SystemAlert(
                key: 'workers-expiring:'.$from,
                title: $count($workers, 'worker').': work permit or passport expires within 60 days',
                text: 'Active workers whose work permit (PLKS) or passport expires in the next 60 days. Remind the contractors to renew them in time.',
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
