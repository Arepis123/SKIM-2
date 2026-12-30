<?php

namespace Database\Seeders;

use App\Models\ActivityLog;
use App\Models\ApprovalFlow;
use App\Models\ApprovalFlowStep;
use App\Models\ApprovalRequest;
use App\Models\Contractor;
use App\Models\PaymentRequest;
use App\Models\PermitRenewal;
use App\Models\PermitRenewalLog;
use App\Models\PermitRenewalWorker;
use App\Models\User;
use App\Models\Worker;
use App\Notifications\PaymentRequestNotice;
use App\Notifications\PermitRenewalNotice;
use App\Support\PhoneNumber;
use App\Support\StatusLists;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * PLKS renewal sample data, all made up, for the sample Normal workers as they stand: the seeder changes no worker.
 * Every renewal goes through the app's own steps (Processed, each step of its approval setup by its approver in
 * Notifications, JIM with the Lanjutan payment, the green card, the CIDB temporary pass, then the upload to e-CLAB, or
 * telling the contractor and the handover) with the clock set back to when each happened, so the approval history,
 * tracking log and notices are as the app writes them. One from e-CLAB has only the payment's ref. no., as e-CLAB's API
 * sends. The money for a renewal's green cards is asked for and transferred before they are processed, and its receipt
 * is on the request (with no file behind it), but for the latest.
 *
 * History: a worker whose permit ends within the next year had it renewed a year before, each renewal for a few workers
 * of one contractor whose permits ended about the same time. About ECLAB_SHARE percent came from e-CLAB through its API
 * (with an eCLAB no.) while the permits had more than COUNTER_WITHIN_DAYS days left, and COUNTER_SHARE percent at the
 * counter, a few days before the permits ended or, for LATE_SHARE percent of those, after: a Special Pass workorder.
 * The rest were renewed some other way and are not here. Each got as far as its dates allow by now (a counter
 * renewal took 44 days at the median in legacy), so those from the last six weeks or so are still with JIM; the
 * worker's record has the new permit date already, as the sample workers' permits are taken as they are. Of the
 * older ones, the latest wait for the green card, the CIDB temporary pass, the upload to e-CLAB, the contractor to be told or to
 * collect the passports. Now and then an approver returned one
 * for correction before it went through, JIM did not renew a worker whose permit has since expired, or an earlier
 * application for the same workers was closed. Notices are kept for the last three weeks only, and the older ones
 * have been read.
 *
 * Set cases (PIPELINE): renewals in progress now, at every point from a fresh draft to waiting for JIM's result,
 * for workers whose permits are about to end or have ended; workers already due are picked last, so the dashboard
 * still has some due at the counter. Runs after NotificationSeeder (which clears every approval request); safe to
 * run again on its own, which replaces every renewal. addApproved() only adds renewals approved at every step
 * (APPROVED_CASES), keeping the others: ApprovedRenewalSeeder runs it. addForPayments() does so with renewals at each
 * step of the payments (PAYMENT_CASES): PaymentRenewalSeeder runs it.
 */
class RenewalSeeder extends Seeder
{
    private const OFFICERS = ['Nor Hayati Ahmad', 'Faizal Rahim', 'Lim Siew Peng', 'Aida Kamaruddin', 'Chong Mei Ling'];

    /** Percent of the renewals the workers' permits show that came from e-CLAB, and that were made at the counter. */
    private const ECLAB_SHARE = 45;

    private const COUNTER_SHARE = 40;

    /** Percent of the counter renewals applied for after the permits had expired: Special Pass workorders. */
    private const LATE_SHARE = 20;

    /** Why an approver returned a renewal for correction, by the step's legacy_key. */
    private const RETURNS = [
        'finance_verified' => "The payment does not match Finance's record. Please check it.",
        'hou_verified' => 'The FOMEMA slip for one worker is not clear. Please get a clearer copy from the contractor.',
        'ceo_approved' => 'Please confirm the levy amount with Finance first.',
    ];

    /** What an approver sometimes notes when approving, by the step's legacy_key. */
    private const STEP_COMMENTS = [
        'finance_verified' => 'Payment received in full.',
        'ceo_approved' => 'Approved.',
    ];

    private const CLOSE_REASONS = [
        'The contractor withdrew the application.',
        'Documents not complete: the contractor will apply again with the full set.',
        'Payment not made: the contractor will apply again once it is paid.',
    ];

    /** Percent of the green cards the employer pays CIDB for, with nothing asked for (legacy: about 4%). */
    private const GC_BY_EMPLOYER_SHARE = 4;

    private const NOT_RENEWED = [
        'FOMEMA: unsuitable (medical).',
        'JIM did not renew: the employer must apply for this worker again.',
    ];

    /** Why a worker Immigration held up (PermitRenewal::HOLD_REASONS) was left out in the end, in a renewal of the past. */
    private const LEFT_OUT = [
        'special_pass' => 'Special Pass still pending at Immigration: the employer will apply for this worker again.',
        'senarai_syak' => 'Senarai Syak: Immigration would not clear this worker.',
        'details_to_correct' => 'Details to amend: not amended in time. The employer will apply for this worker again.',
    ];

    /** Notes to follow up in the tracking log: the point they were logged after, what they say, and what was done. */
    private const NOTES = [
        ['created', 'The runner will bring the original passports by noon.', 'Passports received.'],
        ['submitted', "JIM asked for a copy of the employer's SSM certificate.", 'Copy sent to JIM.'],
        ['jim_received', 'The contractor asked to collect the passports early.', 'Told the contractor the CIDB temporary pass is not in yet.'],
        ['contractor_told', 'The contractor has not collected the passports yet.', 'Called the contractor again: they will collect them on Monday.'],
    ];

    /** The same, for a renewal from e-CLAB: no passports come to the counter. */
    private const ECLAB_NOTES = [
        ['submitted', "JIM asked for a copy of the employer's SSM certificate.", 'Copy sent to JIM.'],
        ['jim_received', 'The contractor asked in e-CLAB when the ePass will be ready.', 'Replied that it goes up in e-CLAB once the CIDB temporary pass is in.'],
    ];

    /** How many days ahead a worker's permit may end for a renewal in progress to take them, unless its case says (ahead). */
    private const DUE_AHEAD_DAYS = 45;

    /**
     * Renewals in progress now. days: working days ago it was received; stop: where it is now (draft; an approval step's
     * legacy_key: waiting there; returned: a draft again after the return; submitted: Lanjutan to be asked for; lanjutan_asked:
     * its payment request in approval; paid: with JIM; jim_received: the green card to be asked for; gc_asked: that waiting
     * for Finance; gc_transferred: to process; gc_processed: the receipt to come); must: a worker it needs, if there is one; eclab:
     * from e-CLAB, if its workers' permits had more than COUNTER_WITHIN_DAYS days left (otherwise at the counter);
     * ahead: how many days ahead a permit may end (DUE_AHEAD_DAYS by default), the soonest picked first.
     */
    private const PIPELINE = [
        ['days' => 0, 'stop' => 'draft', 'size' => 2, 'must' => 'no_permit', 'documents' => ['passport', 'fomema'], 'receipt' => false,
            'note' => ['created', "The runner will bring the employer's application letter and the next-of-kin details tomorrow.", null]],
        ['days' => 3, 'stop' => 'returned', 'size' => 2, 'return' => 'finance_verified'],
        // Complete: only waiting for someone to tick Processed
        ['days' => 0, 'stop' => 'draft', 'size' => 3],
        ['days' => 1, 'stop' => 'draft', 'size' => 1, 'eclab' => true],
        ['days' => 1, 'stop' => 'finance_verified', 'size' => 2],
        ['days' => 2, 'stop' => 'hou_verified', 'size' => 2, 'new_passport' => true],
        ['days' => 6, 'stop' => 'ceo_approved', 'size' => 3, 'return' => 'hou_verified'],
        ['days' => 5, 'stop' => 'approved', 'size' => 2, 'min' => 2, 'new_passport' => true],
        ['days' => 7, 'stop' => 'closed', 'size' => 2, 'close' => 'The contractor will renew these workers online in e-CLAB instead.'],
        ['days' => 8, 'stop' => 'submitted', 'size' => 1, 'eclab' => true],
        ['days' => 12, 'stop' => 'paid', 'size' => 2, 'must' => 'expired', 'jim_note' => 'Special pass issued by JIM, valid for one month.',
            'note' => ['submitted', 'Called JIM: the result is expected next week.', null]],
        // A worker Immigration hold up waits on hold (the last one picked) while the others go on
        ['days' => 9, 'stop' => 'lanjutan_asked', 'size' => 3, 'min' => 2, 'hold' => 'special_pass'],
        ['days' => 26, 'stop' => 'contractor_told', 'size' => 3, 'min' => 2, 'hold' => 'senarai_syak',
            'note' => ['submitted', 'Senarai Syak: asked Immigration when the worker on hold will be cleared.', null]],
        ...self::APPROVED_CASES,
    ];

    /**
     * Approved, still to submit to JIM, each of at least min workers (the user, 18 Dec 2026: for trying the
     * split submission to JIM), from the counter and from e-CLAB (when every permit has more than COUNTER_WITHIN_DAYS
     * days left). In PIPELINE, and added on their own by addApproved(). The first are of ten workers or more, as a
     * contractor sometimes sends (the user, 18 Dec 2026): few applications have that many due at once, so they take
     * permits ending up to a year ahead.
     */
    private const APPROVED_CASES = [
        ['days' => 2, 'stop' => 'approved', 'size' => 15, 'min' => 10, 'ahead' => 365],
        ['days' => 3, 'stop' => 'approved', 'size' => 12, 'min' => 10, 'ahead' => 365, 'eclab' => true],
        ['days' => 5, 'stop' => 'approved', 'size' => 11, 'min' => 10, 'ahead' => 365],
        ['days' => 6, 'stop' => 'approved', 'size' => 10, 'min' => 10, 'ahead' => 365, 'eclab' => true],
        ['days' => 7, 'stop' => 'approved', 'size' => 10, 'min' => 10, 'ahead' => 365],
        ['days' => 3, 'stop' => 'approved', 'size' => 3, 'min' => 2],
        ['days' => 4, 'stop' => 'approved', 'size' => 2, 'min' => 2, 'eclab' => true],
        ['days' => 4, 'stop' => 'approved', 'size' => 4, 'min' => 2, 'must' => 'expired'],
        ['days' => 6, 'stop' => 'approved', 'size' => 3, 'min' => 2, 'eclab' => true],
        ['days' => 7, 'stop' => 'approved', 'size' => 5, 'min' => 2],
        ['days' => 8, 'stop' => 'approved', 'size' => 2, 'min' => 2],
    ];

    /**
     * At each step of the payments, for trying them (the user, 30 Dec 2026): drafts to take through from the start, Lanjutan
     * to ask for, green cards of several applications to ask for in one request, then one waiting for Finance, one to
     * process and one with the receipt to come. Only added on their own, by addForPayments().
     */
    private const PAYMENT_CASES = [
        ['days' => 0, 'stop' => 'draft', 'size' => 3, 'min' => 2, 'ahead' => 120],
        ['days' => 1, 'stop' => 'draft', 'size' => 2, 'min' => 2, 'ahead' => 120, 'eclab' => true],
        ['days' => 8, 'stop' => 'submitted', 'size' => 3, 'min' => 2, 'ahead' => 120],
        ['days' => 9, 'stop' => 'submitted', 'size' => 2, 'min' => 2, 'ahead' => 120, 'eclab' => true],
        ['days' => 31, 'stop' => 'jim_received', 'size' => 4, 'min' => 2, 'ahead' => 120],
        ['days' => 32, 'stop' => 'jim_received', 'size' => 3, 'min' => 2, 'ahead' => 120, 'eclab' => true],
        ['days' => 33, 'stop' => 'jim_received', 'size' => 2, 'min' => 2, 'ahead' => 120],
        ['days' => 34, 'stop' => 'jim_received', 'size' => 2, 'min' => 2, 'ahead' => 120, 'eclab' => true],
        ['days' => 35, 'stop' => 'gc_asked', 'size' => 3, 'min' => 2, 'ahead' => 120],
        ['days' => 36, 'stop' => 'gc_transferred', 'size' => 3, 'min' => 2, 'ahead' => 120],
        ['days' => 37, 'stop' => 'gc_processed', 'size' => 2, 'min' => 2, 'ahead' => 120, 'eclab' => true],
    ];

    /** The real time: Carbon's test clock is moved to each action as it is replayed. */
    private Carbon $now;

    /** Who ticks Processed: the first on its status list. */
    private User $processor;

    /** @var list<User> the staff who take renewals to JIM and back */
    private array $officers;

    /** @var Collection<int, ApprovalFlowStep> the approval steps of a PLKS renewal, in order, with their approvers */
    private Collection $approvalSteps;

    /** @var array<string, Collection<int, ApprovalFlowStep>> the same of a payment request, by its purpose (PaymentRequest::PURPOSES) */
    private array $paymentSteps;

    /** For an approval step with no approver yet: the app lets a Super Admin decide any step. */
    private ?User $superAdmin;

    /** @var array<int, Contractor> */
    private array $contractors;

    /** @var array<int, list<Worker>> workers whose permit has expired, by contractor: for JIM not to renew */
    private array $expired = [];

    /** @var list<string> passport nos. in use */
    private array $passportNos;

    /** The last eCLAB no. given out: e-CLAB numbers its applications in one running sequence. */
    private int $eclabNo;

    public function run(): void
    {
        mt_srand(2612);
        $this->now = now();
        $this->eclabNo = mt_rand(1800, 2200);
        $this->clear();
        $workers = $this->prepare();
        if (! $workers) {
            return;
        }

        try {
            $this->replayAll($this->historyPlans($workers));
            // After the history, so they leave out its workers still in a renewal
            $this->replayAll($this->pipelinePlans($workers));
        } finally {
            Carbon::setTestNow();
        }

        $this->tidyNotices();
    }

    /**
     * Approved renewals (APPROVED_CASES), added to those there are: no renewal is taken out.
     *
     * @return int how many were added (fewer when not enough workers of one application are free)
     */
    public function addApproved(): int
    {
        return $this->add(self::APPROVED_CASES);
    }

    /** Renewals at each step of the payments (PAYMENT_CASES), added in the same way: how many were. */
    public function addForPayments(): int
    {
        return $this->add(self::PAYMENT_CASES);
    }

    /**
     * Set cases added to the renewals there are. Nothing goes in the activity log, as for the rest of the sample data.
     *
     * @param  list<array<string, mixed>>  $cases
     */
    private function add(array $cases): int
    {
        $this->now = now();
        // e-CLAB numbers its applications in one running sequence: after the last one here
        $this->eclabNo = (int) PermitRenewal::whereNotNull('eclab_no')->pluck('eclab_no')->map(fn (string $no) => (int) preg_replace('/\D/', '', $no))->max();
        $workers = $this->prepare();
        if (! $workers) {
            return 0;
        }
        $there = ['renewals' => (int) PermitRenewal::max('id'), 'payments' => (int) PaymentRequest::max('id'), 'approvals' => (int) ApprovalRequest::max('id')];

        try {
            $plans = $this->pipelinePlans($workers, $cases);
            ActivityLog::withoutRecording(fn () => $this->replayAll($plans));
        } finally {
            Carbon::setTestNow();
        }
        $this->tidyNotices($there);

        return count($plans);
    }

    /**
     * The staff who do each step, and the workers renewals can be for: contractors' active Normal workers (not CLAB's
     * own), as the renewal form takes them. Null, with a warning, when no one can tick Processed or decide a step.
     *
     * @return Collection<int, Worker>|null
     */
    private function prepare(): ?Collection
    {
        $this->superAdmin = User::where('role', User::ROLE_SUPER_ADMIN)->orderBy('id')->first();
        $this->approvalSteps = ApprovalFlow::with('steps.approver')->where('type', 'permit_renewal')->sole()->steps;
        $this->paymentSteps = collect(['lanjutan', 'green_card'])
            ->mapWithKeys(fn (string $purpose) => [$purpose => ApprovalFlow::with('steps.approver')->where('type', "payment_{$purpose}")->sole()->steps])->all();
        $processor = StatusLists::members(PermitRenewal::processedList())->first() ?? $this->superAdmin;
        if (! $processor || (! $this->superAdmin && collect([$this->approvalSteps, ...$this->paymentSteps])->flatten()->contains(fn (ApprovalFlowStep $step) => ! $step->approver))) {
            $this->command?->warn('RenewalSeeder needs someone on the Processed by Operation list and an approver on every step, or a Super Admin (see DatabaseSeeder).');

            return null;
        }
        $this->processor = $processor;
        $this->officers = array_values(array_filter([$processor, User::where('role', User::ROLE_STAFF)->whereKeyNot($processor->id)->get()->first(fn (User $user) => $user->canEdit(PermitRenewal::MODULE))]));

        $workers = Worker::where('type', 'normal')->where('status', 'active')->orderBy('id')->get();
        $this->contractors = Contractor::whereKey($workers->pluck('contractor_id')->unique())->get()->keyBy('id')->all();
        $workers = $workers->filter(fn (Worker $w) => isset($this->contractors[$w->contractor_id]))->values();
        $this->passportNos = Worker::whereNotNull('passport_no')->pluck('passport_no')->all();
        $expired = $workers->filter(fn (Worker $w) => $w->permit_expires_at?->lt($this->now->copy()->subWeek()))
            ->sortBy(fn (Worker $w) => $w->substatus === 'Permit Expired' ? 0 : 1);
        foreach ($expired as $worker) {
            $this->expired[$worker->contractor_id][] = $worker;
        }

        return $workers;
    }

    /**
     * In the order they came in, so the workorder nos. follow.
     *
     * @param  list<array<string, mixed>>  $plans
     */
    private function replayAll(array $plans): void
    {
        usort($plans, fn (array $a, array $b) => $a['at'] <=> $b['at']);
        foreach ($plans as $plan) {
            $this->replay($plan);
        }
    }

    /** Take out the renewals of an earlier run, with their payment requests, approval requests and notices. */
    private function clear(): void
    {
        $payments = PaymentRequest::whereHas('lines', fn ($line) => $line->whereNotNull('permit_renewal_worker_id'))->pluck('id');
        $requests = $this->approvalRequests()->pluck('id');
        DB::table('notifications')->whereIn('data->approval_request_id', $requests)->delete();
        DB::table('notifications')->where('type', PermitRenewalNotice::class)->delete();
        DB::table('notifications')->where('type', PaymentRequestNotice::class)->whereIn('data->payment_request_id', $payments)->delete();
        ApprovalRequest::whereKey($requests)->delete();
        PaymentRequest::whereKey($payments)->delete();
        foreach (['permit_renewal_logs', 'permit_renewal_workers', 'permit_renewals'] as $table) {
            DB::table($table)->delete();
        }
    }

    // ----- Plans -----

    /**
     * The counter renewals behind the workers' current permits: workers of one contractor, nationality and year group
     * whose permits end within days of each other were renewed together, received a few days either side of the old
     * permit's end.
     *
     * @param  Collection<int, Worker>  $workers
     * @return list<array<string, mixed>>
     */
    private function historyPlans(Collection $workers): array
    {
        $from = $this->now->copy()->startOfDay()->addDays(PermitRenewal::COUNTER_WITHIN_DAYS);
        $until = $this->now->copy()->startOfDay()->addYearNoOverflow()->addDays(PermitRenewal::COUNTER_WITHIN_DAYS - 1);
        $plans = [];

        $renewable = $workers->filter(fn (Worker $w) => $w->permit_expires_at?->between($from, $until));
        foreach ($renewable->groupBy(fn (Worker $w) => $this->application($w, $w->permit_expires_at->copy()->subYearNoOverflow())) as $contractorWorkers) {
            $group = [];
            foreach ($contractorWorkers->sortBy('permit_expires_at')->values() as $worker) {
                if ($group && (count($group) >= 5 || $group[0]->permit_expires_at->diffInDays($worker->permit_expires_at) > 9 || $this->chance(25))) {
                    $plans[] = $this->historyPlan($group);
                    $group = [];
                }
                $group[] = $worker;
            }
            $plans[] = $this->historyPlan($group);
        }
        $plans = array_values(array_filter($plans));
        if ($plans === []) {
            return [];
        }

        // The latest of those back from JIM by now: one with the green card to process (with a worker not renewed, if one
        // can be); from e-CLAB, one to upload; from the counter, one with the contractor still to be told, one waiting for
        // them to collect the passports, one sent back by courier, and one whose CIDB temporary pass has not come yet
        usort($plans, fn (array $a, array $b) => $b['at'] <=> $a['at']);
        $back = array_keys(array_filter($plans, fn (array $plan) => $plan['at']->lte($this->now->copy()->subDays(45))));
        $set = [];
        if ($back !== []) {
            $jim = collect($back)->take(6)->first(fn (int $i) => isset($this->expired[$plans[$i]['contractor']->id])) ?? $back[0];
            $plans[$jim]['stop'] = 'jim_received';
            $plans[$jim]['workers'] = [...$plans[$jim]['workers'], ...$this->notRenewed($plans[$jim])];
            $rest = collect($back)->reject(fn (int $i) => $i === $jim);
            $eclab = $rest->filter(fn (int $i) => $plans[$i]['eclab'])->values();
            $counter = $rest->reject(fn (int $i) => $plans[$i]['eclab'])->values();
            $stops = [[$eclab, 0, 'tp_received'], [$counter, 0, 'tp_received'], [$counter, 1, 'contractor_told'], [$counter, 3, 'gc_processed']];
            foreach ($stops as [$from, $nth, $stop]) {
                if (isset($from[$nth])) {
                    $plans[$from[$nth]]['stop'] = $stop;
                }
            }
            if (isset($counter[2])) {
                $plans[$counter[2]]['handover'] = 'courier';
            }
            $set = [$jim, ...$eclab->take(1), ...$counter->take(4)];
        }

        foreach ($plans as $i => $plan) {
            if (in_array($i, $set, true)) {
                continue;
            }
            if ($this->chance(4)) {
                $plans[$i]['workers'] = [...$plan['workers'], ...$this->notRenewed($plan)];
            } elseif ($this->chance(4)) {
                // One Immigration held up, put on hold at the submission and left out at JIM's result
                $plans[$i]['workers'] = [...$plan['workers'], ...array_map(fn (array $entry) => ['hold' => $this->pick(array_keys(PermitRenewal::HOLD_REASONS)), 'not_renewed' => null] + $entry, $this->notRenewed($plan))];
            }
            // An earlier application for the same workers, closed before it went anywhere
            if ($this->chance(8)) {
                $plans[] = [
                    'at' => $this->onWeekday($plan['at']->copy()->subDays(mt_rand(14, 30))),
                    'stop' => 'closed',
                    'close' => $this->pick(self::CLOSE_REASONS),
                    'note' => null,
                ] + $plan;
            }
        }

        return $plans;
    }

    /**
     * @param  list<Worker>  $group
     * @return array<string, mixed>|null
     */
    private function historyPlan(array $group): ?array
    {
        $contractor = $this->contractors[$group[0]->contractor_id];
        $lastPermits = collect($group)->map(fn (Worker $w) => $w->permit_expires_at->copy()->subYearNoOverflow());
        $roll = mt_rand(1, 100);
        $eclab = $roll <= self::ECLAB_SHARE;
        if (! $eclab && $roll > self::ECLAB_SHARE + self::COUNTER_SHARE) {
            return null;
        }
        $at = $this->onWeekday(match (true) {
            // Online, while the permits had more than COUNTER_WITHIN_DAYS days left
            $eclab => $lastPermits->min()->copy()->subDays(mt_rand(PermitRenewal::COUNTER_WITHIN_DAYS + 1, 45)),
            // At the counter after the permits had expired (a Special Pass), or in their last days
            $this->chance(self::LATE_SHARE) => $lastPermits->max()->copy()->addDays(mt_rand(1, 30)),
            default => $lastPermits->max()->copy()->subDays(mt_rand(0, PermitRenewal::COUNTER_WITHIN_DAYS - 1)),
        });

        // Long enough ago to be through the approval chain
        if ($at->gt($this->now->copy()->subDays(14)) || ! $this->canApply($contractor, $at)) {
            return null;
        }

        return [
            'contractor' => $contractor,
            'at' => $at,
            'stop' => 'completed',
            'return' => $this->chance(12) ? $this->pick(['finance_verified', 'hou_verified', 'hou_verified', 'ceo_approved']) : null,
            'note' => $this->chance(16) ? $this->pick($eclab ? self::ECLAB_NOTES : self::NOTES) : null,
            'eclab' => $eclab,
            'natural' => true,
            'workers' => array_map(fn (Worker $w) => [
                'worker' => $w,
                'last' => $w->permit_expires_at->copy()->subYearNoOverflow(),
                'new' => $w->permit_expires_at->copy(),
                // Renewed with a new passport, now on the worker's record
                'old_passport' => $w->old_passport_no && $this->chance(50),
            ], $group),
        ];
    }

    /**
     * A worker of the plan's contractor, nationality and year group whose permit has expired since, as JIM did not
     * renew it; none if there is no such worker.
     *
     * @param  array<string, mixed>  $plan
     * @return list<array<string, mixed>>
     */
    private function notRenewed(array $plan): array
    {
        $contractor = $plan['contractor'];
        $first = $plan['workers'][0];
        $application = $this->application($first['worker'], $first['last']);
        $key = collect($this->expired[$contractor->id] ?? [])->search(fn (Worker $w) => $this->application($w, $w->permit_expires_at) === $application);
        if ($key === false) {
            return [];
        }
        $worker = array_splice($this->expired[$contractor->id], $key, 1)[0];
        if ($this->expired[$contractor->id] === []) {
            unset($this->expired[$contractor->id]);
        }

        return [[
            'worker' => $worker,
            'last' => $worker->permit_expires_at->copy(),
            'new' => $worker->permit_expires_at->copy()->addYearNoOverflow(),
            'not_renewed' => $this->pick(self::NOT_RENEWED),
        ]];
    }

    /**
     * The set cases in progress now, each for workers of one contractor, nationality and year group whose permits are
     * about to end (within the case's ahead) or have ended, and not in another renewal (nor left unrenewed by JIM).
     * Workers already due are picked last.
     *
     * @param  Collection<int, Worker>  $workers
     * @return list<array<string, mixed>>
     */
    private function pipelinePlans(Collection $workers, array $cases = self::PIPELINE): array
    {
        $taken = [...PermitRenewal::workerIdsInOpenRenewals(), ...PermitRenewalWorker::whereIn('outcome', ['not_renewed', 'not_submitted'])->pluck('worker_id')->map(fn ($id) => (int) $id)->all()];
        $dueBy = PermitRenewal::counterWindowEnd();
        $furthest = $this->now->copy()->addDays(max(array_map(fn (array $case) => $case['ahead'] ?? self::DUE_AHEAD_DAYS, $cases)));
        $pool = $workers->reject(fn (Worker $w) => in_array($w->id, $taken, true))
            ->filter(fn (Worker $w) => ! $w->permit_expires_at || $w->permit_expires_at->between($this->now->copy()->subDays(60), $furthest))
            ->filter(fn (Worker $w) => $this->canApply($this->contractors[$w->contractor_id], $this->now))
            ->sortBy(fn (Worker $w) => [$w->permit_expires_at?->lte($dueBy) ? 1 : 0, $w->permit_expires_at?->timestamp ?? PHP_INT_MAX])
            ->groupBy(fn (Worker $w) => $this->application($w, $w->permit_expires_at))->toBase();

        $must = [
            'no_permit' => fn (Worker $w) => ! $w->permit_expires_at,
            // JIM's result makes such a worker Hired again
            'expired' => fn (Worker $w) => $w->substatus === 'Permit Expired' && $w->permit_expires_at,
        ];
        $usedContractors = [];
        $plans = [];

        foreach ($cases as $case) {
            $at = $this->workdaysAgo($case['days']);
            $ahead = $this->now->copy()->addDays($case['ahead'] ?? self::DUE_AHEAD_DAYS);
            $due = $pool->map(fn (Collection $list) => $list->filter(fn (Worker $w) => ! $w->permit_expires_at || $w->permit_expires_at->lte($ahead))->values())->filter->isNotEmpty();
            $pick = fn (Collection $from) => $this->pickWorkers($from, $case['size'], $must[$case['must'] ?? ''] ?? null, $usedContractors, $case['min'] ?? 1);
            // From e-CLAB if workers e-CLAB takes can be found, or else at the counter
            $picked = ($case['eclab'] ?? false) ? $pick($this->eclabTakes($due, $at)) : [];
            if ($picked === []) {
                $picked = $pick($due);
            }
            if ($picked === []) {
                continue;
            }
            $pool->transform(fn (Collection $list) => $list->reject(fn (Worker $w) => in_array($w, $picked, true))->values());
            $plans[] = [
                'contractor' => $this->contractors[$picked[0]->contractor_id],
                'at' => $at,
                'stop' => $case['stop'],
                'return' => $case['return'] ?? null,
                'close' => $case['close'] ?? null,
                'note' => $case['note'] ?? null,
                'documents' => $case['documents'] ?? array_keys(PermitRenewal::REQUIRED_DOCUMENTS),
                'receipt' => $case['receipt'] ?? true,
                'jim_note' => $case['jim_note'] ?? null,
                'eclab' => ($case['eclab'] ?? false) && collect($picked)->every(fn (Worker $w) => $w->permit_expires_at?->gte($at->copy()->addDays(PermitRenewal::COUNTER_WITHIN_DAYS))),
                'natural' => false,
                'workers' => array_map(fn (Worker $w, int $n) => [
                    'worker' => $w,
                    'last' => $w->permit_expires_at?->copy(),
                    'new' => ($w->permit_expires_at ?? $at)->copy()->addYearNoOverflow(),
                    // Keyed in at the counter, from the new passport the contractor brought
                    'new_passport' => ($case['new_passport'] ?? false) && $n === 0 ? [$this->newPassportNo($w->passport_no), $at->copy()->addYearsNoOverflow(10)->subDay()] : null,
                    'hold' => $n === count($picked) - 1 ? $case['hold'] ?? null : null,
                ], $picked, array_keys($picked)),
            ];
        }

        return $plans;
    }

    /**
     * The pool's workers e-CLAB takes on $at: those whose permit has more than COUNTER_WITHIN_DAYS days left.
     *
     * @param  Collection<string, Collection<int, Worker>>  $pool  by application
     * @return Collection<string, Collection<int, Worker>>
     */
    private function eclabTakes(Collection $pool, Carbon $at): Collection
    {
        $from = $at->copy()->addDays(PermitRenewal::COUNTER_WITHIN_DAYS);

        return $pool->map(fn (Collection $list) => $list->filter(fn (Worker $w) => $w->permit_expires_at?->gte($from))->values())->filter->isNotEmpty();
    }

    /**
     * Up to $size workers of one application (see application()), the first passing $must if any worker does; of a
     * contractor not used yet if there is one. With $min above one, at least $min of them (none if no application has
     * that many), of an application with $size if there is one. A worker with no permit date on record only as $must:
     * staff key one in before sending a renewal on. The workers picked are taken out of the pool.
     *
     * @param  Collection<string, Collection<int, Worker>>  $pool  by application
     * @param  list<int>  $usedContractors
     * @return list<Worker>
     */
    private function pickWorkers(Collection $pool, int $size, ?Closure $must, array &$usedContractors, int $min = 1): array
    {
        $hasPermit = fn (Worker $w) => (bool) $w->permit_expires_at;
        // An application with a worker passing $first and $count workers with a permit date
        $enough = fn (Closure $first, int $count) => fn (Collection $list) => $list->contains($first) && $list->filter($hasPermit)->count() >= $count;
        $atLeast = $min > 1 ? $min : 0;
        if (! $must || ! $pool->contains($enough($must, $atLeast))) {
            $must = $hasPermit;
        }
        $candidates = $pool->filter($enough($must, $atLeast));
        if ($min > 1 && $candidates->contains($enough($must, $size))) {
            $candidates = $candidates->filter($enough($must, $size));
        }
        $fresh = $candidates->reject(fn (Collection $list) => in_array($list->first()->contractor_id, $usedContractors, true));
        $application = ($fresh->isNotEmpty() ? $fresh : $candidates)->keys()->shuffle(mt_rand())->first();
        if ($application === null) {
            return [];
        }

        $list = $pool[$application];
        $first = $list->first($must);
        $picked = [$first, ...$list->filter($hasPermit)->reject(fn (Worker $w) => $w->is($first))->take($size - 1)->all()];
        $pool[$application] = $list->reject(fn (Worker $w) => in_array($w, $picked, true))->values();
        $usedContractors[] = $first->contractor_id;

        return $picked;
    }

    // ----- Replay -----

    /**
     * Take the plan through the app, each action at its time. A natural plan stops at the first action still to come;
     * a set case reaches its stop, its actions brought forward to now if need be.
     *
     * @param  array<string, mixed>  $plan
     */
    private function replay(array $plan): void
    {
        $times = [];
        $renewal = $this->receive($plan, $times);
        $this->advance($renewal, $plan, $times);
        $this->note($renewal, $plan, $times);
        Carbon::setTestNow();
    }

    /**
     * The draft, as keyed in at the counter or received from e-CLAB, with the workorder type its workers call for.
     *
     * @param  array<string, mixed>  $plan
     * @param  array<string, Carbon>  $times  when each point was reached
     */
    private function receive(array $plan, array &$times): PermitRenewal
    {
        $t = $plan['at']->copy()->setTime(mt_rand(8, 11), mt_rand(0, 59));
        $this->reach($t, false);
        $times['created'] = $t;
        $eclabNo = ($plan['eclab'] ?? false) ? 'eCLAB-'.($this->eclabNo += mt_rand(1, 9)) : null;
        $createdBy = $eclabNo ? 'e-CLAB' : $this->pick(['Nor Hayati Ahmad', 'Faizal Rahim']);
        $branch = $this->chance(70) ? 'KL' : $this->pick(['JB', 'PG', 'KTN']);
        $paid = $plan['receipt'] ?? true;

        $renewal = PermitRenewal::create([
            'workorder_no' => PermitRenewal::nextWorkorderNo($plan['at']),
            'workorder_type' => PermitRenewal::workorderTypeFor(array_column($plan['workers'], 'last'), $plan['at']),
            'eclab_no' => $eclabNo,
            'contractor_id' => $plan['contractor']->id,
            'branch' => $branch,
            'status' => 'draft',
            'submitted_at' => $plan['at'],
            // Whoever keys it in at the counter attends to it; the person in charge is set when it is processed
            'attending_officer' => $eclabNo ? null : $createdBy,
            'created_by' => $createdBy,
            'sender_name' => $plan['contractor']->pic_name ?: 'Company runner',
            'sender_phone' => PhoneNumber::international($plan['contractor']->phone ?: '03-4000 0000'),
            'sender_email' => $plan['contractor']->email,
            // Only the counter takes the required documents
            'documents_received' => $eclabNo ? null : collect($plan['documents'] ?? array_keys(PermitRenewal::REQUIRED_DOCUMENTS))
                ->mapWithKeys(fn (string $key) => [$key => ['on' => $plan['at']->toDateString(), 'by' => $createdBy]])->all(),
            // e-CLAB's API sends only the payment's ref. no.
            'receipt_no' => match (true) {
                ! $paid => null,
                (bool) $eclabNo => sprintf('OR-L-%06d-%d', mt_rand(100000, 999999), mt_rand(1000, 99999)),
                default => 'OR'.mt_rand(100000, 199999).'-KL',
            },
            'fees' => $paid && ! $eclabNo ? array_keys(PermitRenewal::FEES) : null,
        ]);
        $this->addWorkers($renewal, $plan['workers']);
        $count = count($plan['workers']);
        $workers = $count.' '.str('worker')->plural($count);
        PermitRenewalLog::event($renewal, $eclabNo
            ? "Application {$eclabNo} received from e-CLAB as a draft with {$workers}."
            : "{$renewal->workorderTypeLabel()} application received at the counter as a draft with {$workers}.", $createdBy);

        return $renewal;
    }

    /**
     * From the draft to where the plan stops.
     *
     * @param  array<string, mixed>  $plan
     * @param  array<string, Carbon>  $times  when each point was reached
     */
    private function advance(PermitRenewal $renewal, array $plan, array &$times): void
    {
        $t = $times['created'];
        if ($plan['stop'] === 'draft') {
            return;
        }
        if ($plan['stop'] === 'closed') {
            $t = $this->daysAfter($t, 2, 6);
            $this->reach($t, false);
            $renewal->close($this->officer(), $plan['close'], $t);

            return;
        }

        // Processed, then its approval: an approver may return it once, and it goes round again
        $returned = false;
        do {
            $again = false;
            $t = $returned ? $this->daysAfter($t, 1, 2) : $this->later($t);
            $this->reach($t, false);
            if ($why = $renewal->markProcessed($this->processor)) {
                throw new LogicException("Renewal {$renewal->workorder_no}: {$why}");
            }

            foreach ($this->approvalSteps as $approvalStep) {
                $step = (string) $approvalStep->legacy_key;
                if ($plan['stop'] === $step) {
                    return;
                }
                $t = in_array($step, ['finance_verified', 'ceo_approved'], true) && $this->chance(40) ? $this->daysAfter($t, 1, 1) : $this->later($t);
                $this->reach($t, false);

                if (! $returned && $plan['return'] === $step) {
                    $this->decide($renewal, $approvalStep, self::RETURNS[$step], returned: true);
                    if ($plan['stop'] === 'returned') {
                        return;
                    }
                    $returned = $again = true;
                    break;
                }
                $this->decide($renewal, $approvalStep, $this->chance(15) ? (self::STEP_COMMENTS[$step] ?? null) : null, returned: false);
            }
        } while ($again);

        // Once approved: each point is reached only if its time has come (for a natural plan)
        $natural = $plan['natural'];
        $t = $this->daysAfter($t, 1, 4);
        if ($plan['stop'] === 'approved' || ! $this->reach($t, $natural)) {
            return;
        }
        $this->submit($renewal, $plan, $t);
        $times['submitted'] = $t;

        // Lanjutan is asked for and paid, then JIM's result comes
        if ($plan['stop'] === 'submitted' || ! $paidOn = $this->payLanjutan($renewal, $plan, $this->later($t))) {
            return;
        }
        $t = $this->daysAfter($t, 14, 24)->max($this->later($paidOn))->copy();
        if ($plan['stop'] === 'paid' || ! $this->reach($t, $natural)) {
            return;
        }
        $this->jimResult($renewal, $plan, $t);
        $times['jim_received'] = $t;

        // Each step for the workers at it: a worker on hold, or not renewed, is not among them
        $t = $this->daysAfter($t, 0, 3);
        if ($plan['stop'] === 'jim_received' || ! $this->reach($t, $natural) || ! $processedOn = $this->greenCards($renewal, $plan, $t)) {
            return;
        }
        $t = $this->daysAfter($processedOn, 1, 4);
        if ($plan['stop'] === 'gc_processed' || ! $this->reach($t, $natural)) {
            return;
        }
        if ($ids = $this->at($renewal, 'gc_processed')) {
            $renewal->recordTp($this->officer(), $t, $t->copy()->addYear(), $ids);
        }
        $times['tp_received'] = $t;

        // From e-CLAB: the ePass and the TP go up in e-CLAB, the end for those workers
        $t = $this->daysAfter($t, 0, 2);
        if ($plan['stop'] === 'tp_received' || ! $this->reach($t, $natural)) {
            return;
        }
        if ($renewal->isFromEclab()) {
            if ($ids = $this->at($renewal, 'tp_received')) {
                $renewal->uploadToEclab($this->officer(), $t, $ids);
            }

            return;
        }

        // At the counter: the contractor is told, then collects the passports or has them sent by courier
        if ($ids = $this->at($renewal, 'tp_received')) {
            $renewal->tellContractor($this->officer(), $t, $this->chance(75) ? 'email' : 'phone', $ids);
        }
        $times['contractor_told'] = $t;

        $t = $this->daysAfter($t, 0, 10);
        if ($plan['stop'] === 'contractor_told' || ! $this->reach($t, $natural)) {
            return;
        }
        if ($ids = $this->at($renewal, 'contractor_told')) {
            $type = $plan['handover'] ?? ($this->chance(25) ? 'courier' : 'counter');
            $renewal->handOver($this->officer(), $t, $type, $type === 'courier' ? sprintf('ER%09dMY', mt_rand(100000000, 999999999)) : null, $ids);
        }
    }

    /** @return list<int> the IDs of the renewal's workers whose next step is $step (PermitRenewal::NEXT_ACTIONS) */
    private function at(PermitRenewal $renewal, string $step): array
    {
        return $renewal->load('workers.paymentRequests')->workersAtStep($step)->pluck('id')->all();
    }

    /**
     * Ask for the Lanjutan payment from $t on, for the renewal's workers waiting for it. Returns when it was paid
     * (settle()), or $t if no one waits for it; null when that has not come yet, or the plan stops at it.
     *
     * @param  array<string, mixed>  $plan
     */
    private function payLanjutan(PermitRenewal $renewal, array $plan, Carbon $t): ?Carbon
    {
        $waiting = $renewal->workers()->with('paymentRequests')->get()->filter(fn (PermitRenewalWorker $w) => $w->canBeInPaymentFor('lanjutan'));
        if ($waiting->isEmpty()) {
            return $t;
        }
        if (! $this->reach($t, $plan['natural'])) {
            return null;
        }
        $requests = PermitRenewal::requestPayment($this->officer(), 'lanjutan', $waiting->mapWithKeys(fn (PermitRenewalWorker $w) => [
            $w->id => PaymentRequest::lanjutanAmount($w->nationality, $w->renewal_year, $renewal->isSpecialPass()) ?? PaymentRequest::DEFAULT_AMOUNTS['lanjutan'],
        ])->all());
        $paidOn = $this->settle($requests, $t, $plan['natural'], $plan['stop'] === 'lanjutan_asked');
        $renewal->refresh();

        return $paidOn;
    }

    /**
     * The green cards of the renewal's workers waiting for them, from $t on: paid by the employer, or with the money staff
     * ask for, once it is transferred to them (settle()). They then add the receipt, but for a renewal the plan stops right
     * after. Returns when they were processed, or $t if no one waits for it; null when that has not come yet, or the plan
     * stops before it.
     *
     * @param  array<string, mixed>  $plan
     */
    private function greenCards(PermitRenewal $renewal, array $plan, Carbon $t): ?Carbon
    {
        $ids = $this->at($renewal, 'jim_received');
        if ($ids === []) {
            return $t;
        }
        $by = $this->officer();
        $invoice = sprintf('PFHQP%s%07d', $t->format('ym'), mt_rand(1, 9999999));
        // Not where the plan stops on the way to the money
        if (! str_starts_with($plan['stop'], 'gc_') && $this->chance(self::GC_BY_EMPLOYER_SHARE)) {
            $renewal->processGreenCards($by, $t, $invoice, true, $ids);

            return $t;
        }

        $requests = PaymentRequest::askForGreenCards($by, 'plks', $ids);
        $transferredOn = $plan['stop'] === 'gc_asked' ? null : $this->settle($requests, $t, $plan['natural']);
        if ($transferredOn === null || $plan['stop'] === 'gc_transferred') {
            return null;
        }
        $t = $this->later($transferredOn);
        if (! $this->reach($t, $plan['natural'])) {
            return null;
        }
        $renewal->processGreenCards($by, $t, $invoice, false, $ids);
        if ($plan['stop'] !== 'gc_processed') {
            $requests->each(function (PaymentRequest $request) use ($by, $invoice, $renewal) {
                $request->files()->create(['file_name' => "Resit {$invoice}.pdf", 'size' => mt_rand(60, 400) * 1024,
                    'path' => "payment-request-receipts/{$request->id}/sample-{$renewal->id}.pdf", 'uploaded_by' => $by->name, 'uploaded_by_id' => $by->id]);
                $request->proofAdded();
            });
        }

        return $t;
    }

    /**
     * Every step approves $requests from $t on, then they are marked paid: when they were, or null if that has not come
     * yet ($natural), or they are to stay at the second step ($stays).
     *
     * @param  Collection<int, PaymentRequest>  $requests
     */
    private function settle(Collection $requests, Carbon $t, bool $natural, bool $stays = false): ?Carbon
    {
        $purpose = $requests->first()->purpose;

        foreach ($this->paymentSteps[$purpose] as $n => $step) {
            // Still at the second step: approved by the first only
            if ($n === 1 && $stays) {
                return null;
            }
            $t = $this->later($t);
            if (! $this->reach($t, $natural)) {
                return null;
            }
            $requests->each(fn (PaymentRequest $request) => $this->decide($request, $step, null, returned: false));
        }

        $t = $this->later($t);
        if (! $this->reach($t, $natural)) {
            return null;
        }
        $payer = StatusLists::members('payment.mark_paid')->first() ?? $this->superAdmin;
        $requests->each(fn (PaymentRequest $request) => $request->markPaid($payer, $t, $purpose === 'lanjutan' ? sprintf('FPX%08d', mt_rand(1, 99999999)) : null));

        return $t;
    }

    /**
     * To JIM: every worker, but one the plan has Immigration hold up, who waits on hold for the reason. One held for a
     * Special Pass has one applied for, with the reason staff give on the renewal page.
     *
     * @param  array<string, mixed>  $plan
     */
    private function submit(PermitRenewal $renewal, array $plan, Carbon $on): void
    {
        $holds = collect($plan['workers'])->filter(fn (array $entry) => $entry['hold'] ?? null)->mapWithKeys(fn (array $entry) => [$entry['worker']->id => $entry['hold']]);
        $waiting = $renewal->workers()->where('stage', 'approved')->get();
        $held = $waiting->filter(fn (PermitRenewalWorker $w) => $holds->has($w->worker_id));

        $renewal->submitToJim($this->officer(), $on, $plan['jim_note'] ?? ($this->chance(10) ? 'Special pass issued by JIM, valid for one month.' : null),
            $waiting->diff($held)->modelKeys(), $held->mapWithKeys(fn (PermitRenewalWorker $w) => [$w->id => $holds[$w->worker_id]])->all(),
            'Pending permit renewal');
    }

    /**
     * The workers as PermitRenewal::addWorkers() takes them, with their permits as they were then.
     *
     * @param  list<array<string, mixed>>  $entries
     */
    private function addWorkers(PermitRenewal $renewal, array $entries): void
    {
        foreach ($entries as $entry) {
            $worker = $entry['worker'];
            $renewal->workers()->create([
                'worker_id' => $worker->id,
                'name' => $worker->name,
                'passport_no' => ($entry['old_passport'] ?? false) ? $worker->old_passport_no : $worker->passport_no,
                'nationality' => $worker->nationality,
                'date_of_birth' => $worker->date_of_birth,
                'next_of_kin_name' => $worker->next_of_kin_name,
                'next_of_kin_relationship' => $worker->next_of_kin_relationship,
                'permit_no' => $worker->permit_no,
                'permit_expires_at' => $entry['last'],
                'new_permit_expires_at' => $entry['new'],
                'renewal_year' => $this->renewalYear($worker, $entry['last'] ?? $renewal->submitted_at),
                'new_passport_no' => $entry['new_passport'][0] ?? null,
                'new_passport_expires_at' => $entry['new_passport'][1] ?? null,
            ]);
        }

        $renewal->update(['workers_count' => count($entries)]);
    }

    /** The step it waits at approved, or the renewal or payment request returned for correction, by the step's approver. */
    private function decide(PermitRenewal|PaymentRequest $subject, ApprovalFlowStep $step, ?string $note, bool $returned): void
    {
        $request = $subject->approvalRequest()->firstOrFail();
        $by = $step->approver ?? $this->superAdmin;
        $why = $returned ? $request->returnForCorrection($by, (string) $note) : $request->approve($by, $note);
        if ($why) {
            throw new LogicException("{$subject->approvalName()}: {$why}");
        }
        $subject->refresh();
    }

    /**
     * JIM's result: renewed to the permit date the worker has now, or not renewed. A new passport goes on the renewal
     * after, as the worker's record has it already.
     *
     * @param  array<string, mixed>  $plan
     */
    private function jimResult(PermitRenewal $renewal, array $plan, Carbon $on): void
    {
        $entries = collect($plan['workers'])->keyBy(fn (array $entry) => $entry['worker']->id)->all();
        $renewal->load('workers');

        // In a renewal of the past, a worker on hold was never let through: left out by now
        if ($plan['natural']) {
            foreach ($renewal->workers->filter->isOnHold() as $held) {
                $renewal->leaveOut($held, $this->officer(), self::LEFT_OUT[$held->hold_reason]);
            }
        }

        $withJim = $renewal->workersAtStep('paid');
        if ($withJim->isEmpty()) {
            return;
        }
        $results = $withJim->mapWithKeys(fn (PermitRenewalWorker $w) => [$w->id => [
            'renewed' => ! isset($entries[$w->worker_id]['not_renewed']),
            'expires_at' => $w->new_permit_expires_at->toDateString(),
            'note' => $entries[$w->worker_id]['not_renewed'] ?? null,
        ]])->all();

        $renewal->recordJimResult($this->officer(), $on, sprintf('JIM/PLKS/%s/%05d', $on->format('y'), mt_rand(1, 99999)), $results);

        foreach ($renewal->workers as $w) {
            if ($entries[$w->worker_id]['old_passport'] ?? false) {
                $w->update(['new_passport_no' => $w->labourWorker->passport_no, 'new_passport_expires_at' => $w->labourWorker->passport_expires_at]);
            }
        }
    }

    /**
     * The plan's note to follow up, logged a little after the point it belongs to (if reached): done unless it is
     * from the last day or has nothing done to it yet.
     *
     * @param  array<string, mixed>  $plan
     * @param  array<string, Carbon>  $times
     */
    private function note(PermitRenewal $renewal, array $plan, array $times): void
    {
        [$point, $remarks, $action] = $plan['note'] ?? [null, null, null];
        if (! isset($times[$point])) {
            return;
        }

        $at = $this->past($this->later($times[$point]));
        $done = $action && $at->lt($this->now->copy()->subDay());
        PermitRenewalLog::create([
            'permit_renewal_id' => $renewal->id,
            'kind' => 'note',
            'logged_at' => $at,
            'attend_by' => $this->pick(self::OFFICERS),
            'remarks' => $remarks,
            'action' => $done ? $action : null,
            'action_by' => $done ? $this->pick(self::OFFICERS) : null,
            'completed_at' => $done ? $at->copy()->addDays(mt_rand(0, 2))->min($this->now) : null,
        ]);
    }

    /**
     * Notices only for the last three weeks, as older ones would have been cleared; those over two days old have been
     * read, unless what they ask for is still waiting. Renewals only added leave the notices of those there before alone:
     * $there is the last ID of each before them.
     *
     * @param  array{renewals: int, payments: int, approvals: int}  $there
     */
    private function tidyNotices(array $there = ['renewals' => 0, 'payments' => 0, 'approvals' => 0]): void
    {
        $requests = $this->approvalRequests()->where('id', '>', $there['approvals'])->pluck('id');
        $pending = $this->approvalRequests()->where('status', 'pending')->pluck('id');
        $renewals = PermitRenewal::where('id', '>', $there['renewals'])->pluck('id');
        $waiting = PermitRenewal::where('status', 'in_approval')->pluck('id');
        $payments = PaymentRequest::where('kind', 'plks')->where('id', '>', $there['payments'])->pluck('id');
        $ours = fn () => DB::table('notifications')->where(fn ($q) => $q->where(fn ($q) => $q->where('type', PermitRenewalNotice::class)->whereIn('data->permit_renewal_id', $renewals))
            ->orWhereIn('data->approval_request_id', $requests)
            ->orWhere(fn ($q) => $q->where('type', PaymentRequestNotice::class)->whereIn('data->payment_request_id', $payments)));

        $ours()->where('created_at', '<', $this->now->copy()->subDays(21))->delete();
        $ours()->whereNull('read_at')->where('created_at', '<', $this->now->copy()->subDays(2))
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('type', PermitRenewalNotice::class)->whereNotIn('data->permit_renewal_id', $waiting))
                ->orWhere(fn ($q) => $q->whereIn('data->approval_request_id', $requests)->whereNotIn('data->approval_request_id', $pending)))
            ->update(['read_at' => DB::raw('created_at')]);
    }

    /** @return Builder<ApprovalRequest> those of PLKS renewals and of their payment requests */
    private function approvalRequests(): Builder
    {
        return ApprovalRequest::query()->where(fn (Builder $q) => $q->where('subject_type', 'permit_renewal')
            ->orWhere(fn (Builder $q) => $q->where('subject_type', 'payment_request')
                ->whereIn('subject_id', PaymentRequest::whereHas('lines', fn (Builder $line) => $line->whereNotNull('permit_renewal_worker_id'))->select('id'))));
    }

    // ----- Helpers -----

    /** Whether $contractor could apply on $at and a week after, as its CLAB membership stood. */
    private function canApply(Contractor $contractor, Carbon $at): bool
    {
        foreach ([$at, $at->copy()->addWeek()] as $day) {
            Carbon::setTestNow($day);
            $problem = PermitRenewal::contractorProblem($contractor);
            Carbon::setTestNow();
            if ($problem) {
                return false;
            }
        }

        return true;
    }

    /**
     * Set the clock to $t for the next action. If $t is still to come: false when $stopIfLater, otherwise the action
     * is brought forward to half an hour ago.
     */
    private function reach(Carbon &$t, bool $stopIfLater): bool
    {
        if ($t->gt($this->now->copy()->subMinutes(30))) {
            if ($stopIfLater) {
                return false;
            }
            $t = $this->past($t);
        }
        Carbon::setTestNow($t->copy());

        return true;
    }

    /** Not later than half an hour ago. */
    private function past(Carbon $at): Carbon
    {
        return $at->copy()->min($this->now->copy()->subMinutes(30));
    }

    /** A few hours after $at, in office hours (8.30 am to 5.30 pm) on a working day. */
    private function later(Carbon $at): Carbon
    {
        $next = $at->copy()->addMinutes(mt_rand(120, 480));
        if ($next->hour < 8 || ($next->hour === 8 && $next->minute < 30)) {
            $next->setTime(8, 30)->addMinutes(mt_rand(0, 90));
        } elseif ($next->hour > 17 || ($next->hour === 17 && $next->minute > 30)) {
            $next->addDay()->setTime(8, 30)->addMinutes(mt_rand(0, 90));
        }

        return $this->onWeekday($next);
    }

    /** $min to $max days after $at, in office hours on a working day, and after $at. */
    private function daysAfter(Carbon $at, int $min, int $max): Carbon
    {
        $day = $this->onWeekday($at->copy()->addDays(mt_rand($min, $max))->setTime(mt_rand(9, 16), mt_rand(0, 59)));

        return $day->max($this->later($at))->copy();
    }

    private function onWeekday(Carbon $at): Carbon
    {
        while ($at->isWeekend()) {
            $at->addDay();
        }

        return $at;
    }

    /** The working day $days working days before today (or before the last working day, at a weekend). */
    private function workdaysAgo(int $days): Carbon
    {
        $day = $this->now->copy()->startOfDay();
        if ($day->isWeekend()) {
            $day->previousWeekday();
        }

        return $day->subWeekdays($days);
    }

    /** The application a worker goes in, as the renewal form splits them: one per contractor, nationality and year group. */
    private function application(Worker $worker, ?Carbon $lastPermit): string
    {
        return $worker->contractor_id.' · '.$worker->nationality.' · '.PermitRenewal::yearGroupFor($this->renewalYear($worker, $lastPermit ?? $this->now));
    }

    /** As PermitRenewal::renewalYearFor(), for the permit as it was then. */
    private function renewalYear(Worker $worker, Carbon $lastPermit): ?int
    {
        return $worker->entered_at ? (int) $worker->entered_at->diffInYears($lastPermit) + 1 : null;
    }

    /** One of those who take renewals to JIM and back. */
    private function officer(): User
    {
        return $this->pick($this->officers);
    }

    /** A made-up passport no. in the same form as $old, not anyone's yet. */
    private function newPassportNo(?string $old): string
    {
        $prefix = $old && ctype_alpha($old[0]) ? strtoupper($old[0]) : 'A';
        $digits = max(strlen((string) $old) - 1, 7);
        do {
            $no = $prefix.str_pad((string) mt_rand(0, 10 ** $digits - 1), $digits, '0', STR_PAD_LEFT);
        } while (in_array($no, $this->passportNos, true));
        $this->passportNos[] = $no;

        return $no;
    }

    private function chance(int $percent): bool
    {
        return mt_rand(1, 100) <= $percent;
    }

    private function pick(array $items): mixed
    {
        return $items[array_rand($items)];
    }
}
