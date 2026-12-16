<?php

namespace App\Support;

use App\Models\ApprovalRequest;
use App\Models\Contractor;
use App\Models\LeaveApplication;
use App\Models\LocalTransfer;
use App\Models\User;
use App\Models\VdrBatch;
use App\Models\Worker;

/**
 * What needs attention, on Home with the box menu (Settings > Menu: Boxes), counted live from the same rules as the
 * daily alerts (skim:alerts), from the modules the user opens (Super Admin > Users). Each part links to the list, already filtered.
 *  - for(): badges on a group's boxes, e.g. Labour > All labours.
 *  - summary(): one line under the greeting above the top-level boxes, which have no badges (the user found them busy there).
 */
class MenuAlerts
{
    /**
     * A badge for each page that has something needing attention, by menu key (see App\Support\Menu).
     *
     * @return array<string, array{label: string, title: string, color: string, url: string}>
     */
    public static function for(User $user): array
    {
        ['contractors' => $contractors, 'workers' => $workers, 'notBack' => $notBack] = self::counts($user);

        return array_filter([
            'contractors' => $contractors ? [
                'label' => "{$contractors} expiring",
                'title' => self::count($contractors, 'contractor').': membership or CIDB expires within 60 days',
                'color' => 'amber',
                'url' => self::contractorsUrl(),
            ] : null,
            'labours' => $workers ? [
                'label' => "{$workers} expiring",
                'title' => self::count($workers, 'worker').': work permit or passport expires within 60 days',
                'color' => 'amber',
                'url' => self::workersUrl(),
            ] : null,
            'leave' => $notBack ? [
                'label' => "{$notBack} not back",
                'title' => self::count($notBack, 'worker').' not back from leave',
                'color' => 'red',
                'url' => self::leaveUrl(),
            ] : null,
        ]);
    }

    /**
     * Everything needing attention, most urgent first, including what has no box of its own: outsource workers due
     * back to CLAB, and approval requests (an approver's to decide; anyone else's own, still waiting). Empty: all clear.
     *
     * @return list<array{label: string, title: string, color: string, url: string}>
     */
    public static function summary(User $user): array
    {
        ['contractors' => $contractors, 'workers' => $workers, 'notBack' => $notBack] = self::counts($user);

        $dueBack = $user->canOpen('local-transfer') ? LocalTransfer::dueBackToClab()->pluck('contract_ends_at') : collect();
        $dueBackOverdue = $dueBack->filter(fn ($end) => $end->isPast())->count();
        $vdrDueBack = $user->canOpen('vdr') ? VdrBatch::dueBackToClab()->pluck('contract_ends_at') : collect();
        $vdrDueBackOverdue = $vdrDueBack->filter(fn ($end) => $end->isPast())->count();

        $approver = $user->isCeo();
        $requests = ApprovalRequest::where('status', 'pending')
            ->when($approver,
                fn ($q) => $q->where('requested_by', '!=', $user->id),
                fn ($q) => $q->where('requested_by', $user->id))
            ->count();

        $vdrSteps = $user->canOpen('vdr') ? VdrBatch::waitingFor($user)->count() : 0;
        $transferSteps = $user->canOpen('local-transfer') ? LocalTransfer::waitingFor($user)->count() : 0;

        return array_values(array_filter([
            $transferSteps ? [
                'label' => self::count($transferSteps, 'local transfer').' to verify',
                'title' => 'Waiting for HOU Operation',
                'color' => 'amber',
                'url' => route('local-transfers.index', ['status' => 'requested']),
            ] : null,
            $vdrSteps ? [
                'label' => self::count($vdrSteps, 'VDR batch').' waiting for you',
                'title' => 'Your step of the approval chain',
                'color' => 'amber',
                'url' => route('vdr.workorders.index', ['waiting' => 1]),
            ] : null,
            $notBack ? [
                'label' => self::count($notBack, 'worker').' not back from leave',
                'title' => 'Past their return date and not yet marked back',
                'color' => 'red',
                'url' => self::leaveUrl(),
            ] : null,
            $dueBack->isNotEmpty() ? [
                'label' => $dueBack->count().' due back to CLAB'.($dueBackOverdue ? ", {$dueBackOverdue} overdue" : ''),
                'title' => 'Outsource transfers whose contract ends within 60 days or has ended',
                'color' => $dueBackOverdue ? 'red' : 'amber',
                'url' => route('local-transfers.index', ['due_back' => 1]),
            ] : null,
            $vdrDueBack->isNotEmpty() ? [
                'label' => self::count($vdrDueBack->count(), 'VDR batch').' due back to CLAB'.($vdrDueBackOverdue ? ", {$vdrDueBackOverdue} overdue" : ''),
                'title' => 'Outsource VDR batches whose contract ends within 60 days or has ended',
                'color' => $vdrDueBackOverdue ? 'red' : 'amber',
                'url' => route('vdr.workorders.index', ['due_back' => 1]),
            ] : null,
            $contractors ? [
                'label' => self::count($contractors, 'contractor').' expiring',
                'title' => 'Membership or CIDB expires within 60 days',
                'color' => 'amber',
                'url' => self::contractorsUrl(),
            ] : null,
            $workers ? [
                'label' => self::count($workers, 'worker').' with permits expiring',
                'title' => 'Work permit or passport expires within 60 days',
                'color' => 'amber',
                'url' => self::workersUrl(),
            ] : null,
            $requests ? [
                'label' => $approver ? self::count($requests, 'request').' to approve' : self::count($requests, 'request').' awaiting approval',
                'title' => $approver ? 'Waiting for your decision' : 'Sent by you, waiting for the CEO',
                'color' => 'blue',
                'url' => route('notifications', ['tab' => 'approvals']),
            ] : null,
        ]));
    }

    /** @return array{contractors: int, workers: int, notBack: int} what needs attention in the modules the user opens; 0 for the rest */
    private static function counts(User $user): array
    {
        return [
            'contractors' => $user->canOpen('contractor') ? Contractor::expiringSoon()->count() : 0,
            'workers' => $user->canOpen('labour') ? Worker::where('workers.status', 'active')->expiringSoon()->count() : 0,
            'notBack' => $user->canOpen('labour') ? LeaveApplication::notReturned()->count() : 0,
        ];
    }

    private static function count(int $n, string $word): string
    {
        return $n.' '.str($word)->plural($n);
    }

    private static function contractorsUrl(): string
    {
        return route('contractors.index', ['expiring' => 1]);
    }

    private static function workersUrl(): string
    {
        return route('labour.workers', ['status' => 'active', 'expiring' => 1]);
    }

    private static function leaveUrl(): string
    {
        return route('labour.leave', ['status' => 'overdue']);
    }
}
