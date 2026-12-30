<?php

namespace App\Support;

use App\Models\ApprovalRequest;
use App\Models\Contractor;
use App\Models\LeaveApplication;
use App\Models\LocalTransfer;
use App\Models\OutsourceRenewal;
use App\Models\PaymentAdvice;
use App\Models\PaymentRequest;
use App\Models\PermitRenewal;
use App\Models\User;
use App\Models\VdrBatch;
use App\Models\VdrQuota;
use App\Models\Worker;

/**
 * What needs attention, on Home, counted live from the same rules as the daily alerts (skim:alerts), from the modules
 * the user opens (Super Admin > Users). Each part links to the list, already filtered.
 * With the sidebar:
 *  - figures(): In your modules, beside the work waiting for the user itself (WorkToDo).
 * With the box menu (Settings > Menu: Boxes):
 *  - for(): badges on a group's boxes, e.g. Labour > All labours.
 *  - summary(): one line under the greeting above the top-level boxes, which have no badges (the user found them busy there)
 *    but for topLevel(): what waits for the user, then figures().
 *  - topLevel(): the CEO's Approval requests box, with the requests waiting for their decision (the CEO have no header bell).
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
     * The one badge on the top-level boxes: the CEO's Approval requests, with the requests waiting for their decision.
     *
     * @return array<string, array{label: string, title: string, color: string, url: string}>
     */
    public static function topLevel(User $user): array
    {
        $waiting = $user->isCeo() ? ApprovalRequest::waitingForDecisionBy($user)->count() : 0;

        return $waiting ? ['approval-requests' => [
            'label' => "{$waiting} to approve",
            'title' => self::count($waiting, 'request').' waiting for your decision',
            'color' => 'amber',
            'url' => route('notifications', ['tab' => 'approvals']),
        ]] : [];
    }

    /**
     * Everything needing attention, what waits for the user first, then their modules' figures, most urgent first,
     * including what has no box of its own: applications returned to them, outsource workers due back to CLAB, and the
     * approval requests waiting for the user's decision. Empty: all clear.
     *
     * @return list<array{label: string, title: string, color: string, url: string}>
     */
    public static function summary(User $user): array
    {
        $requests = ApprovalRequest::waitingForDecisionBy($user)->count();

        $vdrTicks = $user->canOpen('vdr') ? VdrBatch::waitingFor($user)->count() : 0;
        $plksTicks = $user->canOpen('renewal') ? PermitRenewal::waitingFor($user)->count() : 0;
        $outsourceTicks = $user->canOpen('renewal') ? OutsourceRenewal::waitingFor($user)->count() : 0;

        return array_values(array_filter([
            $vdrTicks ? [
                'label' => self::count($vdrTicks, 'VDR batch').' waiting for you',
                'title' => 'To be received, processed or closed off',
                'color' => 'amber',
                'url' => route('vdr.workorders.index', ['waiting' => 1]),
            ] : null,
            $plksTicks ? [
                'label' => self::count($plksTicks, 'PLKS renewal').' waiting for you',
                'title' => 'To be processed or closed off',
                'color' => 'amber',
                'url' => route('renewals.index', ['waiting' => 1]),
            ] : null,
            $outsourceTicks ? [
                'label' => self::count($outsourceTicks, 'outsource renewal').' waiting for you',
                'title' => 'To be processed or closed off',
                'color' => 'amber',
                'url' => route('outsource-renewals.index', ['waiting' => 1]),
            ] : null,
            ...self::payments($user, 'vdr', 'VDR '),
            ...self::payments($user, 'renewal'),
            // Each by itself, to its own page: no list shows only these
            ...ApprovalRequest::returnedTo($user)->map(fn (ApprovalRequest $request): array => [
                'label' => "{$request->title()} returned to you",
                'title' => (string) $request->endedLine(),
                'color' => 'amber',
                'url' => (string) $request->recordUrl(),
            ]),
            ...self::figures($user),
            $requests ? [
                'label' => self::count($requests, 'request').' to approve',
                'title' => 'Waiting for your decision',
                'color' => 'blue',
                'url' => route('notifications', ['tab' => 'approvals']),
            ] : null,
        ]));
    }

    /**
     * $module's payment requests waiting for the user, to pay or to give a receipt for, each count to its own list; $which
     * says whose they are ("VDR ").
     *
     * @return list<?array{label: string, title: string, color: string, url: string}>
     */
    private static function payments(User $user, string $module, string $which = ''): array
    {
        $toPay = PaymentRequest::inModule($module)->toPayBy($user)->count();
        $receiptsToCome = PaymentRequest::inModule($module)->receiptToComeFrom($user)->count();

        return [
            $toPay ? [
                'label' => self::count($toPay, "{$which}payment").' to pay',
                'title' => 'Approved, to pay and mark as paid',
                'color' => 'amber',
                'url' => PaymentRequest::pageIn($module, 'index', ['status' => 'approved']),
            ] : null,
            $receiptsToCome ? [
                'label' => self::count($receiptsToCome, "{$which}green card receipt").' to come from you',
                'title' => 'Money transferred to you: pay CIDB, then add the proforma invoice and the receipt',
                'color' => 'amber',
                'url' => PaymentRequest::pageIn($module, 'index', ['status' => 'receipt_from_me']),
            ] : null,
        ];
    }

    /**
     * What needs attention in the modules the user opens, whoever sees to it, most urgent first.
     *
     * @return list<array{label: string, title: string, color: string, url: string}>
     */
    public static function figures(User $user): array
    {
        ['contractors' => $contractors, 'workers' => $workers, 'notBack' => $notBack] = self::counts($user);

        $dueBack = $user->canOpen('local-transfer') ? LocalTransfer::dueBackToClab()->pluck('contract_ends_at') : collect();
        $dueBackOverdue = $dueBack->filter(fn ($end) => $end->isPast())->count();
        $vdrDueBack = $user->canOpen('vdr') ? VdrBatch::dueBackToClab()->withDueBack()->pluck('due_back_at') : collect();
        $vdrDueBackOverdue = $vdrDueBack->filter(fn ($end) => $end->isPast())->count();

        $atLimit = fn (string $tone): int => $user->canOpen('labour') ? Worker::where('workers.status', 'active')->workLimit($tone)->count() : 0;
        [$pastLimit, $nearLimit] = [$atLimit('over'), $atLimit('soon')];

        $quotas = $user->canOpen('vdr') ? array_intersect_key(VdrQuota::KINDS, $expiring = VdrQuota::openByKind('expiring')) : []; // in the Quota page's tab order
        $advices = $user->canOpen('finance') ? PaymentAdvice::withStatus('waiting')->count() : 0;

        $figures = array_filter([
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
            $pastLimit || $nearLimit ? [
                'label' => self::workLimitLabel($pastLimit, $nearLimit),
                'title' => 'Foreign workers may work in Malaysia for 13 years from their entry date',
                'color' => $pastLimit ? 'red' : 'amber',
                'url' => route('labour.workers', ['status' => 'active', 'limit' => $pastLimit ? 'over' : 'soon']),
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
            $quotas ? [
                'label' => self::count(array_sum(array_column($expiring, 'quotas')), 'VDR quota').' expiring, '.self::count(array_sum(array_column($expiring, 'places')), 'place').' left',
                'title' => 'Within '.VdrQuota::EXPIRING_WITHIN.' days, with places not applied for yet',
                'color' => 'amber',
                'url' => route('vdr.quotas.index', ['kind' => array_key_first($quotas), 'state' => 'expiring']),
            ] : null,
            $advices ? [
                'label' => self::count($advices, 'payment advice').' awaiting payment',
                'title' => 'Issued, with no receipt yet',
                'color' => 'amber',
                'url' => route('finance.advices.index', ['status' => 'waiting']),
            ] : null,
        ]);

        // Red first; otherwise in the order above
        return collect($figures)->sortBy(fn (array $figure): int => $figure['color'] === 'red' ? 0 : 1)->values()->all();
    }

    /** "2 workers past the 13-year limit, 5 reach it within 12 months": of $past and $near, at least one more than 0. */
    public static function workLimitLabel(int $past, int $near): string
    {
        $reach = $near === 1 ? 'reaches' : 'reach';
        $within = 'within '.Worker::WORK_LIMIT_WARNING_MONTHS.' months';

        return match (true) {
            $past && $near => self::count($past, 'worker')." past the 13-year limit, {$near} {$reach} it {$within}",
            $past > 0 => self::count($past, 'worker').' past the 13-year limit',
            default => self::count($near, 'worker')." {$reach} the 13-year limit {$within}",
        };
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
