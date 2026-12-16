<?php

namespace Database\Seeders;

use App\Models\ApprovalRequest;
use App\Models\Contractor;
use App\Models\PermitRenewal;
use App\Models\PermitRenewalLog;
use App\Models\PermitRenewalWorker;
use App\Models\User;
use App\Models\Worker;
use App\Notifications\PermitRenewalNotice;
use Closure;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * PLKS renewal sample data, all made up, for the sample Normal workers as they stand: the seeder changes no worker.
 * Every renewal goes through the app's own steps (sent for approval, each staff step, the CEO's approval request in
 * Notifications, JIM, the CIDB temporary pass, then the upload to e-CLAB, or telling the contractor and the handover)
 * with the clock set back to when each happened, so the approval history, tracking log and notices are as the app
 * writes them. One from e-CLAB has only the payment's ref. no., as e-CLAB's API sends.
 *
 * History: a worker whose permit ends within the next year had it renewed a year before, each renewal for a few workers
 * of one contractor whose permits ended about the same time. About ECLAB_SHARE percent came from e-CLAB through its API
 * (with an eCLAB no.) while the permits had more than COUNTER_WITHIN_DAYS days left, and COUNTER_SHARE percent at the
 * counter, a few days before the permits ended or, for LATE_SHARE percent of those, after: a Special Pass workorder.
 * The rest were renewed some other way and are not here. Each got as far as its dates allow by now (a counter
 * renewal took 44 days at the median in legacy), so those from the last six weeks or so are still with JIM; the
 * worker's record has the new permit date already, as the sample workers' permits are taken as they are. Of the
 * older ones, the latest wait for the CIDB temporary pass, the upload to e-CLAB, the contractor to be told or to
 * collect the passports. Now and then a step sent one back to
 * Operation before it went through, JIM did not renew a worker whose permit has since expired, or an earlier
 * application for the same workers was closed. Notices are kept for the last three weeks only, and the older ones
 * have been read.
 *
 * Set cases (PIPELINE): renewals in progress now, at every point from a fresh draft to waiting for JIM's result,
 * for workers whose permits are about to end or have ended; workers already due are picked last, so the dashboard
 * still has some due at the counter. Runs after NotificationSeeder (which clears every approval request); safe to
 * run again on its own.
 */
class RenewalSeeder extends Seeder
{
    private const OFFICERS = ['Nor Hayati Ahmad', 'Faizal Rahim', 'Lim Siew Peng', 'Aida Kamaruddin', 'Chong Mei Ling'];

    /** Percent of the renewals the workers' permits show that came from e-CLAB, and that were made at the counter. */
    private const ECLAB_SHARE = 45;

    private const COUNTER_SHARE = 40;

    /** Percent of the counter renewals applied for after the permits had expired: Special Pass workorders. */
    private const LATE_SHARE = 20;

    /** Why a step sent a renewal back to Operation. */
    private const RETURNS = [
        'finance_verified' => "The payment does not match Finance's record. Please check it.",
        'hou_verified' => 'The FOMEMA slip for one worker is not clear. Please get a clearer copy from the contractor.',
        'ceo_approved' => 'Please confirm the levy amount with Finance first.',
    ];

    /** Comments a step sometimes leaves. */
    private const STEP_COMMENTS = [
        'processed' => 'Documents checked against the passports.',
        'finance_verified' => 'Payment received in full.',
        'ceo_approved' => 'Approved.',
    ];

    private const CLOSE_REASONS = [
        'The contractor withdrew the application.',
        'Documents not complete: the contractor will apply again with the full set.',
        'Payment not made: the contractor will apply again once it is paid.',
    ];

    private const NOT_RENEWED = [
        'FOMEMA: unsuitable (medical).',
        'JIM did not renew: the employer must apply for this worker again.',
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

    /**
     * Renewals in progress now. days: working days ago it was received; stop: where it is now (an approval step's
     * key: waiting there; returned: a draft again after the return); must: a worker it needs, if there is one; eclab:
     * from e-CLAB, if its workers' permits had more than COUNTER_WITHIN_DAYS days left (otherwise at the counter).
     */
    private const PIPELINE = [
        ['days' => 0, 'stop' => 'draft', 'size' => 2, 'must' => 'no_permit', 'documents' => ['passport', 'fomema'], 'receipt' => false,
            'note' => ['created', "The runner will bring the employer's application letter and the next-of-kin details tomorrow.", null]],
        ['days' => 3, 'stop' => 'returned', 'size' => 2, 'return' => 'finance_verified'],
        ['days' => 0, 'stop' => 'received', 'size' => 3],
        ['days' => 1, 'stop' => 'processed', 'size' => 1, 'eclab' => true],
        ['days' => 1, 'stop' => 'finance_verified', 'size' => 2],
        ['days' => 2, 'stop' => 'hou_verified', 'size' => 2, 'new_passport' => true],
        ['days' => 6, 'stop' => 'ceo_approved', 'size' => 3, 'return' => 'hou_verified'],
        ['days' => 5, 'stop' => 'approved', 'size' => 2, 'new_passport' => true],
        ['days' => 7, 'stop' => 'closed', 'size' => 2, 'close' => 'The contractor will renew these workers online in e-CLAB instead.'],
        ['days' => 8, 'stop' => 'submitted', 'size' => 1, 'eclab' => true],
        ['days' => 12, 'stop' => 'submitted', 'size' => 2, 'must' => 'expired', 'jim_note' => 'Special pass issued by JIM, valid for one month.',
            'note' => ['submitted', 'Called JIM: the result is expected next week.', null]],
    ];

    /** The real time: Carbon's test clock is moved to each action as it is replayed. */
    private Carbon $now;

    /** @var array<string, User> the staff holding each position */
    private array $staff;

    private User $ceo;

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

        $this->staff = collect(User::POSITIONS)->map(fn (string $label, string $position) => User::inPosition($position, PermitRenewal::MODULE)->orderBy('id')->first())->filter()->all();
        $ceo = User::approvers()->orderBy('id')->first();
        if (count($this->staff) < count(User::POSITIONS) || ! $ceo) {
            $this->command?->warn('RenewalSeeder needs a staff member in every position and a Management user (see DatabaseSeeder).');

            return;
        }
        $this->ceo = $ceo;

        // Contractors' workers only (not CLAB's own), as the renewal form takes them
        $workers = Worker::where('type', 'normal')->where('status', 'active')->orderBy('id')->get();
        $this->contractors = Contractor::whereKey($workers->pluck('contractor_id')->unique())->get()->keyBy('id')->all();
        $workers = $workers->filter(fn (Worker $w) => isset($this->contractors[$w->contractor_id]))->values();
        $this->passportNos = Worker::whereNotNull('passport_no')->pluck('passport_no')->all();
        $expired = $workers->filter(fn (Worker $w) => $w->permit_expires_at?->lt($this->now->copy()->subWeek()))
            ->sortBy(fn (Worker $w) => $w->substatus === 'Permit Expired' ? 0 : 1);
        foreach ($expired as $worker) {
            $this->expired[$worker->contractor_id][] = $worker;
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

    /** Take out the renewals of an earlier run, with their approval requests and notices. */
    private function clear(): void
    {
        $requests = ApprovalRequest::where('subject_type', 'permit_renewal')->pluck('id');
        DB::table('notifications')->whereIn('data->approval_request_id', $requests)->delete();
        DB::table('notifications')->where('type', PermitRenewalNotice::class)->delete();
        ApprovalRequest::whereKey($requests)->delete();
        foreach (['permit_renewal_logs', 'permit_renewal_approval_steps', 'permit_renewal_workers', 'permit_renewals'] as $table) {
            DB::table($table)->delete();
        }
    }

    // ----- Plans -----

    /**
     * The counter renewals behind the workers' current permits: workers of one contractor whose permits end within
     * days of each other were renewed together, received a few days either side of the old permit's end.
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
        foreach ($renewable->groupBy('contractor_id') as $contractorWorkers) {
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

        // The latest of those back from JIM by now: one waiting for the CIDB temporary pass (with a worker not renewed,
        // if one can be); from e-CLAB, one to upload; from the counter, one with the contractor still to be told, one
        // waiting for them to collect the passports, and one sent back by courier
        usort($plans, fn (array $a, array $b) => $b['at'] <=> $a['at']);
        $back = array_keys(array_filter($plans, fn (array $plan) => $plan['at']->lte($this->now->copy()->subDays(45))));
        $set = [];
        if ($back !== []) {
            $jim = collect($back)->take(6)->first(fn (int $i) => isset($this->expired[$plans[$i]['contractor']->id])) ?? $back[0];
            $plans[$jim]['stop'] = 'jim_received';
            $plans[$jim]['workers'] = [...$plans[$jim]['workers'], ...$this->notRenewed($plans[$jim]['contractor'])];
            $rest = collect($back)->reject(fn (int $i) => $i === $jim);
            $eclab = $rest->filter(fn (int $i) => $plans[$i]['eclab'])->values();
            $counter = $rest->reject(fn (int $i) => $plans[$i]['eclab'])->values();
            $stops = [[$eclab, 0, 'tp_received'], [$counter, 0, 'tp_received'], [$counter, 1, 'contractor_told']];
            foreach ($stops as [$from, $nth, $stop]) {
                if (isset($from[$nth])) {
                    $plans[$from[$nth]]['stop'] = $stop;
                }
            }
            if (isset($counter[2])) {
                $plans[$counter[2]]['handover'] = 'courier';
            }
            $set = [$jim, ...$eclab->take(1), ...$counter->take(3)];
        }

        foreach ($plans as $i => $plan) {
            if (in_array($i, $set, true)) {
                continue;
            }
            if ($this->chance(4)) {
                $plans[$i]['workers'] = [...$plan['workers'], ...$this->notRenewed($plan['contractor'])];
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
     * A worker of $contractor whose permit has expired since, as JIM did not renew it; none if there is no such worker.
     *
     * @return list<array<string, mixed>>
     */
    private function notRenewed(Contractor $contractor): array
    {
        if (empty($this->expired[$contractor->id])) {
            return [];
        }
        $worker = array_shift($this->expired[$contractor->id]);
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
     * The set cases in progress now, each for workers of one contractor whose permits are about to end or have ended,
     * and not in another renewal (nor left unrenewed by JIM). Workers already due are picked last.
     *
     * @param  Collection<int, Worker>  $workers
     * @return list<array<string, mixed>>
     */
    private function pipelinePlans(Collection $workers): array
    {
        $taken = [...PermitRenewal::workerIdsInOpenRenewals(), ...PermitRenewalWorker::where('outcome', 'not_renewed')->pluck('worker_id')->map(fn ($id) => (int) $id)->all()];
        $dueBy = PermitRenewal::counterWindowEnd();
        $pool = $workers->reject(fn (Worker $w) => in_array($w->id, $taken, true))
            ->filter(fn (Worker $w) => ! $w->permit_expires_at || $w->permit_expires_at->between($this->now->copy()->subDays(60), $this->now->copy()->addDays(45)))
            ->filter(fn (Worker $w) => $this->canApply($this->contractors[$w->contractor_id], $this->now))
            ->sortBy(fn (Worker $w) => [$w->permit_expires_at?->lte($dueBy) ? 1 : 0, $w->permit_expires_at?->timestamp ?? PHP_INT_MAX])
            ->groupBy('contractor_id')->toBase();

        $must = [
            'no_permit' => fn (Worker $w) => ! $w->permit_expires_at,
            // JIM's result makes such a worker Hired again
            'expired' => fn (Worker $w) => $w->substatus === 'Permit Expired' && $w->permit_expires_at,
        ];
        $usedContractors = [];
        $plans = [];

        foreach (self::PIPELINE as $case) {
            $picked = $this->pickWorkers($pool, $case['size'], $must[$case['must'] ?? ''] ?? null, $usedContractors);
            if ($picked === []) {
                continue;
            }
            $at = $this->workdaysAgo($case['days']);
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
                ], $picked, array_keys($picked)),
            ];
        }

        return $plans;
    }

    /**
     * Up to $size workers of one contractor, the first passing $must if any worker does; a contractor not used yet if
     * there is one. A worker with no permit date on record only as $must: staff key one in before sending a renewal on.
     * The workers picked are taken out of the pool.
     *
     * @param  Collection<int, Collection<int, Worker>>  $pool  by contractor
     * @param  list<int>  $usedContractors
     * @return list<Worker>
     */
    private function pickWorkers(Collection $pool, int $size, ?Closure $must, array &$usedContractors): array
    {
        $hasPermit = fn (Worker $w) => (bool) $w->permit_expires_at;
        if (! $must || ! $pool->contains(fn (Collection $list) => $list->contains($must))) {
            $must = $hasPermit;
        }
        $candidates = $pool->filter(fn (Collection $list) => $list->contains($must));
        $fresh = $candidates->except($usedContractors);
        $contractorId = ($fresh->isNotEmpty() ? $fresh : $candidates)->keys()->shuffle(mt_rand())->first();
        if ($contractorId === null) {
            return [];
        }

        $list = $pool[$contractorId];
        $first = $list->first($must);
        $picked = [$first, ...$list->filter($hasPermit)->reject(fn (Worker $w) => $w->is($first))->take($size - 1)->all()];
        $pool[$contractorId] = $list->reject(fn (Worker $w) => in_array($w, $picked, true))->values();
        $usedContractors[] = $contractorId;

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
            'person_in_charge' => $this->pick(self::OFFICERS),
            'attending_officer' => $this->chance(60) ? $this->pick(self::OFFICERS) : null,
            'created_by' => $createdBy,
            'sender_name' => $plan['contractor']->pic_name ?: 'Company runner',
            'sender_phone' => $plan['contractor']->phone ?: '03-4000 0000',
            'sender_email' => $plan['contractor']->email,
            // Only the counter takes the required documents
            'documents_received' => $eclabNo ? null : collect($plan['documents'] ?? array_keys(PermitRenewal::REQUIRED_DOCUMENTS))
                ->mapWithKeys(fn (string $key) => [$key => ['on' => $plan['at']->toDateString(), 'by' => $createdBy]])->all(),
            // e-CLAB's API sends only the payment's ref. no.
            'receipt_no' => match (true) {
                ! $paid => null,
                (bool) $eclabNo => sprintf('OR-L-%06d-%d', mt_rand(100000, 999999), mt_rand(1000, 99999)),
                default => 'OR'.mt_rand(100000, 199999).'-'.$branch,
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

        // The approval chain: a step may send it back once, and it goes round again
        $returned = false;
        do {
            $again = false;
            $t = $returned ? $this->daysAfter($t, 1, 2) : $this->later($t);
            $this->reach($t, false);
            $renewal->sendForApproval($this->staff['operation_assistant']);

            foreach (array_keys(PermitRenewal::APPROVAL_STEPS) as $step) {
                if ($plan['stop'] === $step) {
                    return;
                }
                $t = in_array($step, ['finance_verified', 'ceo_approved'], true) && $this->chance(40) ? $this->daysAfter($t, 1, 1) : $this->later($t);
                $this->reach($t, false);

                if (! $returned && $plan['return'] === $step) {
                    $this->decideStep($renewal, $step, self::RETURNS[$step], returned: true);
                    if ($plan['stop'] === 'returned') {
                        return;
                    }
                    $returned = $again = true;
                    break;
                }
                $this->decideStep($renewal, $step, $this->chance(15) ? (self::STEP_COMMENTS[$step] ?? null) : null, returned: false);
            }
        } while ($again);

        // After the CEO's approval: each point is reached only if its time has come (for a natural plan)
        $natural = $plan['natural'];
        $t = $this->daysAfter($t, 1, 4);
        if ($plan['stop'] === 'approved' || ! $this->reach($t, $natural)) {
            return;
        }
        $renewal->submitToJim($this->officer(), $t, $plan['jim_note'] ?? ($this->chance(10) ? 'Special pass issued by JIM, valid for one month.' : null));
        $times['submitted'] = $t;

        $t = $this->daysAfter($t, 14, 24);
        if ($plan['stop'] === 'submitted' || ! $this->reach($t, $natural)) {
            return;
        }
        $this->jimResult($renewal, $plan, $t);
        $times['jim_received'] = $t;

        $t = $this->daysAfter($t, 1, 6);
        if ($plan['stop'] === 'jim_received' || ! $this->reach($t, $natural)) {
            return;
        }
        $renewal->recordTp($this->officer(), $t);
        $times['tp_received'] = $t;

        // From e-CLAB: the ePass and the TP go up in e-CLAB, which completes it
        $t = $this->daysAfter($t, 0, 2);
        if ($plan['stop'] === 'tp_received' || ! $this->reach($t, $natural)) {
            return;
        }
        if ($renewal->isFromEclab()) {
            $renewal->uploadToEclab($this->officer(), $t);

            return;
        }

        // At the counter: the contractor is told, then collects the passports or has them sent by courier
        $renewal->tellContractor($this->officer(), $t, $this->chance(75) ? 'email' : 'phone');
        $times['contractor_told'] = $t;

        $t = $this->daysAfter($t, 0, 10);
        if ($plan['stop'] === 'contractor_told' || ! $this->reach($t, $natural)) {
            return;
        }
        $type = $plan['handover'] ?? ($this->chance(25) ? 'courier' : 'counter');
        $renewal->handOver($this->officer(), $t, $type, $type === 'courier' ? sprintf('ER%09dMY', mt_rand(100000000, 999999999)) : null);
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
                'renewal_year' => $worker->entered_at ? (int) $worker->entered_at->diffInYears($entry['last'] ?? $renewal->submitted_at) + 1 : null,
                'new_passport_no' => $entry['new_passport'][0] ?? null,
                'new_passport_expires_at' => $entry['new_passport'][1] ?? null,
            ]);
        }

        $renewal->update(['workers_count' => count($entries)]);
    }

    /** The waiting step done, or sent back, by whoever holds it: the CEO's in Notifications. */
    private function decideStep(PermitRenewal $renewal, string $step, ?string $comment, bool $returned): void
    {
        if ($step === 'ceo_approved') {
            $request = $renewal->approvalRequest()->firstOrFail();
            if ($returned) {
                $request->reject($this->ceo, (string) $comment);
            } else {
                $request->approve($this->ceo, $comment);
            }
            $renewal->refresh();

            return;
        }

        $holder = $this->staff[PermitRenewal::APPROVAL_STEPS[$step]['position']];
        if ($returned) {
            $renewal->returnToOperation($holder, (string) $comment);
        } else {
            $renewal->completeStep($holder, $comment);
        }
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
        $results = $renewal->workers->mapWithKeys(fn (PermitRenewalWorker $w) => [$w->id => [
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
     * read, unless what they ask for is still waiting.
     */
    private function tidyNotices(): void
    {
        $requests = ApprovalRequest::where('subject_type', 'permit_renewal')->pluck('id');
        $pending = ApprovalRequest::where('subject_type', 'permit_renewal')->where('status', 'pending')->pluck('id');
        $waiting = PermitRenewal::where('status', 'in_approval')->pluck('id');
        $ours = fn () => DB::table('notifications')->where(fn ($q) => $q->where('type', PermitRenewalNotice::class)->orWhereIn('data->approval_request_id', $requests));

        $ours()->where('created_at', '<', $this->now->copy()->subDays(21))->delete();
        $ours()->whereNull('read_at')->where('created_at', '<', $this->now->copy()->subDays(2))
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('type', PermitRenewalNotice::class)->whereNotIn('data->permit_renewal_id', $waiting))
                ->orWhere(fn ($q) => $q->whereIn('data->approval_request_id', $requests)->whereNotIn('data->approval_request_id', $pending)))
            ->update(['read_at' => DB::raw('created_at')]);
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

    /** Operation or its assistant: they take renewals to JIM and back. */
    private function officer(): User
    {
        return $this->pick([$this->staff['operation'], $this->staff['operation_assistant']]);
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
