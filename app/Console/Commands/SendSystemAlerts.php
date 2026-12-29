<?php

namespace App\Console\Commands;

use App\Models\Contractor;
use App\Models\LeaveApplication;
use App\Models\LocalTransfer;
use App\Models\OutsourceRenewal;
use App\Models\PermitRenewal;
use App\Models\User;
use App\Models\VdrBatch;
use App\Models\VdrQuota;
use App\Models\Worker;
use App\Notifications\SystemAlert;
use Illuminate\Console\Command;

/**
 * Daily alerts from SKIM about records that need attention, to those who open the module: workers not back from leave,
 * outsourced workers due back to CLAB, expiring permits, passports and contractor memberships, VDR quotas expiring with
 * places left, and active workers at the 13-year limit. Each alert links to the list, already filtered. An alert goes
 * out at most once a day per user. Whoever sent an application that was rejected in approval is reminded to choose what
 * to undo, until it is closed off (ClosesOffRejection). Super Admins are also told when no one's position is CEO or no one holds an
 * approval step (User::alertApprovalGaps).
 */
class SendSystemAlerts extends Command
{
    protected $signature = 'skim:alerts';

    protected $description = 'Alert users of each module to expiring permits and passports, workers not back from leave, outsourced workers due back to CLAB, expiring contractor memberships, VDR quotas expiring with places left and workers at the 13-year limit, whoever sent a rejected application to close it off, and Super Admins to no CEO or approval steps no one holds';

    public function handle(): int
    {
        $from = today()->toDateString();
        $count = fn (int $n, string $word) => $n.' '.str($word)->plural($n);

        $workers = Worker::where('workers.status', 'active')->expiringSoon()->count();
        $overdue = LeaveApplication::notReturned()->count();
        $dueBack = LocalTransfer::dueBackToClab()->pluck('contract_ends_at');
        $dueBackOverdue = $dueBack->filter(fn ($end) => $end->isPast())->count();
        $vdrDueBack = VdrBatch::dueBackToClab()->withDueBack()->pluck('due_back_at');
        $vdrDueBackOverdue = $vdrDueBack->filter(fn ($end) => $end->isPast())->count();
        $contractors = Contractor::expiringSoon()->count();
        $quotas = VdrQuota::openByKind('expiring');
        $quotaCount = array_sum(array_column($quotas, 'quotas'));
        $quotaPlaces = array_sum(array_column($quotas, 'places'));
        $pastLimit = Worker::where('workers.status', 'active')->workLimit('over')->count();
        $nearLimit = Worker::where('workers.status', 'active')->workLimit('soon')->count();
        $reach = $nearLimit === 1 ? 'reaches' : 'reach';
        $within = 'within '.Worker::WORK_LIMIT_WARNING_MONTHS.' months';

        $alerts = array_filter([
            $overdue ? ['labour', new SystemAlert(
                key: 'leave-overdue:'.$from,
                title: $count($overdue, 'worker').' not back from leave',
                text: "Their return date has passed and no return is recorded. Check with the contractor, then mark each worker as returned or change the worker's status.",
                url: route('labour.leave', ['status' => 'overdue']),
                action: 'View leave not returned',
                color: 'red',
            )] : null,
            $dueBack->isNotEmpty() ? ['local-transfer', new SystemAlert(
                key: 'outsource-due-back:'.$from,
                title: $count($dueBack->count(), 'outsource transfer').' due back to CLAB'.($dueBackOverdue ? ", {$dueBackOverdue} overdue" : ''),
                text: 'The contracts for these outsourced workers end within 60 days or have ended. Arrange with the contractors for the workers to return to CLAB.',
                url: route('local-transfers.index', ['due_back' => 1]),
                action: 'View transfers',
                color: $dueBackOverdue ? 'red' : 'amber',
            )] : null,
            $vdrDueBack->isNotEmpty() ? ['vdr', new SystemAlert(
                key: 'vdr-outsource-due-back:'.$from,
                title: $count($vdrDueBack->count(), 'outsource VDR batch').' due back to CLAB'.($vdrDueBackOverdue ? ", {$vdrDueBackOverdue} overdue" : ''),
                text: 'The contracts for these outsourced workers, brought in by VDR, end within 60 days or have ended. Arrange with the contractors for the workers to return to CLAB.',
                url: route('vdr.workorders.index', ['due_back' => 1]),
                action: 'View workorders',
                color: $vdrDueBackOverdue ? 'red' : 'amber',
            )] : null,
            $workers ? ['labour', new SystemAlert(
                key: 'workers-expiring:'.$from,
                title: $count($workers, 'worker').': work permit or passport expires within 60 days',
                text: 'Active workers whose work permit (PLKS) or passport expires in the next 60 days. Remind the contractors to renew them in time.',
                url: route('labour.workers', ['status' => 'active', 'expiring' => 1]),
                action: 'View workers',
            )] : null,
            $quotaCount ? ['vdr', new SystemAlert(
                key: 'quotas-expiring:'.$from,
                title: $count($quotaCount, 'VDR quota').': expiring within '.VdrQuota::EXPIRING_WITHIN.' days, '.$count($quotaPlaces, 'place').' left',
                text: collect(array_intersect_key(VdrQuota::KINDS, $quotas)) // in the Quota page's tab order
                    ->map(fn (array $kind, string $key) => $kind['label'].': '.$count($quotas[$key]['quotas'], 'quota').', '.$count($quotas[$key]['places'], 'place').' left')->join('; ')
                    .'. Places not applied for by the expiry date can no longer be used. Register batches under them in time.',
                url: route('vdr.quotas.index', ['kind' => array_key_first(array_intersect_key(VdrQuota::KINDS, $quotas)), 'state' => 'expiring']),
                action: 'View quotas',
            )] : null,
            ($pastLimit || $nearLimit) ? ['labour', new SystemAlert(
                key: 'work-limit:'.$from,
                title: match (true) {
                    $pastLimit && $nearLimit => $count($pastLimit, 'worker')." past the 13-year limit, {$nearLimit} {$reach} it {$within}",
                    $pastLimit > 0 => $count($pastLimit, 'worker').' past the 13-year limit',
                    default => $count($nearLimit, 'worker')." {$reach} the 13-year limit {$within}",
                },
                text: 'Foreign workers may work in Malaysia for 13 years from their entry date. No contract can run past it, and after it a worker can only be returned to CLAB.',
                url: route('labour.workers', ['status' => 'active', 'limit' => $pastLimit ? 'over' : 'soon']),
                action: 'View workers',
                color: $pastLimit ? 'red' : 'amber',
            )] : null,
            $contractors ? ['contractor', new SystemAlert(
                key: 'contractors-expiring:'.$from,
                title: $count($contractors, 'contractor').': membership or CIDB expires within 60 days',
                text: 'Contractors whose CLAB membership or CIDB registration expires in the next 60 days. Send a renewal reminder from the contractor\'s Membership tab.',
                url: route('contractors.index', ['expiring' => 1]),
                action: 'View contractors',
            )] : null,
        ]);

        // Each alert goes to those who open its module (Super Admin > Users), so its link opens for them.
        $users = User::active()->get();
        $sent = 0;
        foreach ($alerts as [$module, $alert]) {
            $sent += $alert->sendTo($users->filter(fn (User $user) => $user->canOpen($module)));
        }

        foreach ([VdrBatch::class, PermitRenewal::class, OutsourceRenewal::class] as $kind) {
            foreach ($kind::toCloseOff() as $rejected) {
                $sent += $rejected->closeOffReminder()->sendTo($rejected->closers());
            }
        }

        $sent += User::alertApprovalGaps();

        $this->info("Sent {$sent} ".str('alert')->plural($sent).'.');

        return self::SUCCESS;
    }
}
