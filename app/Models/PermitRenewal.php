<?php

namespace App\Models;

use App\Models\Concerns\CanBeMarkedDone;
use App\Models\Concerns\HasApprovalChain;
use App\Models\Concerns\HasTags;
use App\Notifications\PermitRenewalNotice;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * PLKS renewal: a contractor's application to renew its Normal workers' work permits, as the legacy renewal workorder
 * kept it. It comes from e-CLAB through its API, with e-CLAB's application no. (eclab_no), or at the counter: e-CLAB
 * sends contractors to the counter when it won't take a renewal, usually because the permit has expired or has fewer
 * than COUNTER_WITHIN_DAYS days left, and the contractor brings the workers' passports. SKIM takes any application
 * unless the contractor's CLAB membership has expired (contractorProblem()); what it notices about a worker (the 13-year
 * limit, a passport ending too soon) is a warning. A worker whose permit had already expired needs a Special Pass
 * workorder (WORKORDER_TYPES); SKIM suggests the type and warns when it doesn't fit, but staff decide. Outsource workers
 * are renewed another way, not here. Renewing workers skip the SICW course.
 *
 * The application starts as a draft: staff tick off the required documents (at the counter only) and key in the payment
 * (from e-CLAB, only the payment's ref. no.), and can take workers out. It then goes through CLAB's approval chain (APPROVAL_STEPS, see
 * HasApprovalChain). Once Operation process it, its workers are Renewal In-Progress (IN_PROGRESS_SUBSTATUS), Active or
 * Inactive as they were. Once the CEO approves, each worker goes on alone (PermitRenewalWorker::stage): staff submit them
 * to Immigration (JIM), putting on hold one Immigration hold up (HOLD_REASONS) to submit later; record JIM's result for
 * each as it comes back (a renewed permit is saved on the worker's record and makes them Hired) and the CIDB temporary
 * pass. How a worker finishes depends on where the application came from (nextActionFor()): from e-CLAB, staff upload
 * the ePass and the temporary pass to the e-CLAB portal; at the counter, staff tell the contractor the ePass is ready (by
 * email, with the ePass, or by phone), then hand the passports back (at the counter or by reverse courier). A worker not
 * renewed, or never submitted, needs no temporary pass: at the counter their passport still goes back. The renewal's
 * stage is its least advanced worker's, those on hold left out (syncStage()), and it is complete once its last worker
 * is. Until a worker goes to JIM, staff can close it.
 */
class PermitRenewal extends Model
{
    use CanBeMarkedDone, HasApprovalChain, HasTags;

    protected $guarded = [];

    /**
     * e-CLAB sends a renewal to the counter once the permit has expired or has fewer than this many days left. SKIM does
     * not enforce it: the dashboard uses it to show who is due at the counter.
     */
    public const COUNTER_WITHIN_DAYS = 10;

    /** A renewal not with JIM yet this many days after it was received is followed up (FOLLOW_UPS). */
    public const PROCESSING_DAYS = 5;

    /** A renewal with JIM this many days without the PLKS is followed up (FOLLOW_UPS). */
    public const JIM_DAYS = 30;

    /** A worker on hold this many days is followed up (FOLLOW_UPS). */
    public const HOLD_DAYS = 14;

    /**
     * Why Immigration hold a worker up, so they are put on hold while the others go to JIM (the user, 18 Dec 2026), or,
     * with the outsource renewal, details to correct first, such as a wrong date of birth (the user, 19 Dec 2026).
     */
    public const HOLD_REASONS = ['special_pass' => 'Special Pass', 'senarai_syak' => 'Senarai Syak', 'details_to_correct' => 'Details to correct'];

    /** Renewals to follow up, as the legacy renewal dashboard counted them (scopeFollowUp()). */
    public const FOLLOW_UPS = [
        'unprocessed' => 'Not processed yet',
        'processing' => 'Not with JIM after '.self::PROCESSING_DAYS.' days',
        'held' => 'Worker on hold over '.self::HOLD_DAYS.' days',
        'jim' => 'With JIM over '.self::JIM_DAYS.' days, no PLKS yet',
    ];

    public const STAGES = [
        'draft' => ['label' => 'Draft', 'color' => 'zinc'],
        'in_approval' => ['label' => 'In approval', 'color' => 'amber'],
        'approved' => ['label' => 'Approved, to submit to JIM', 'color' => 'teal'],
        'submitted' => ['label' => 'Submitted to JIM', 'color' => 'blue'],
        'jim_received' => ['label' => 'Received from JIM', 'color' => 'sky'],
        'tp_received' => ['label' => 'CIDB temporary pass received', 'color' => 'violet'],
        'contractor_told' => ['label' => 'Contractor told, passports to collect', 'color' => 'purple'],
        'completed' => ['label' => 'Completed', 'color' => 'green'],
        'closed' => ['label' => 'Closed', 'color' => 'zinc'],
    ];

    /** The module (User::MODULES) whose staff do the approval chain's steps. */
    public const MODULE = 'renewal';

    /**
     * CLAB's approval chain for a renewal, in the legacy renewal workorder's order: Finance verify before HOU Operation.
     * Operation have one step, Mark as processed: the step before it, Received by Operation, was removed at the user's
     * request (17 Dec 2026; FORMER_STEPS). position: the staff position whose step it is (User::POSITIONS); the CEO's
     * step is Management's.
     */
    public const APPROVAL_STEPS = [
        'processed' => ['label' => 'Processed by Operation', 'holder' => 'Operation', 'position' => 'operation', 'action' => 'Mark as processed'],
        'finance_verified' => ['label' => 'Verified by Finance', 'holder' => 'Finance', 'position' => 'finance', 'action' => 'Verify'],
        'hou_verified' => ['label' => 'Verified by HOU Operation', 'holder' => 'HOU Operation', 'position' => 'hou_operation', 'action' => 'Verify'],
        'ceo_approved' => ['label' => 'Approved by CEO', 'holder' => 'the CEO', 'position' => null, 'action' => 'Approve'],
    ];

    /** Steps no longer in APPROVAL_STEPS, by key: their labels, for the approval history of renewals that went through them. */
    public const FORMER_STEPS = ['received' => 'Received by Operation'];

    /**
     * The workorder type, as on the legacy renewal workorder. A Special Pass is needed when a worker's permit had already
     * expired when the renewal was applied for; JIM still renews the permit for a year.
     */
    public const WORKORDER_TYPES = ['plks' => 'Normal/PLKS', 'special_pass' => 'Special Pass'];

    /**
     * A worker's substatus from when Operation process the renewal until JIM's result or they leave it, Active or
     * Inactive as they were (PermitRenewalWorker::markInProgress); a new permit makes them Hired.
     */
    public const IN_PROGRESS_SUBSTATUS = 'Renewal In-Progress';

    /** Stages a renewal ends in. */
    public const ENDED_STAGES = ['completed', 'closed'];

    /** A worker's stages after the CEO's approval, in order (PermitRenewalWorker::stage): the renewal's is its least advanced worker's (syncStage()). */
    public const WORKER_STAGES = ['approved', 'submitted', 'jim_received', 'tp_received', 'contractor_told', 'completed'];

    /**
     * After the CEO's approval: what staff record next for the workers at each stage (for e-CLAB, see ECLAB_NEXT_ACTIONS),
     * in a modal on the renewal page, or on a page of its own (the route named by 'page'). Each is for the workers ticked:
     * the others wait at the stage, so no one waits for a worker held up. 'text' is the one line shown; 'info' the
     * points behind it, in an Info tooltip.
     */
    public const NEXT_ACTIONS = [
        'approved' => ['action' => 'Submit to JIM', 'icon' => 'send', 'modal' => 'renewal-jim-submit',
            'text' => 'Take the application and the passports to JIM, then record the date.',
            'info' => ['If Immigration hold a worker up (Special Pass, Senarai Syak or details to correct), put them on hold to submit later. The others don\'t wait.']],
        'submitted' => ['action' => 'Record JIM result', 'icon' => 'stamp', 'page' => 'renewals.jim-result',
            'text' => "Record each worker's result as their passport comes back.",
            'info' => ['Their new permit date, or that it was not renewed.', 'A renewed permit is saved on the worker\'s record.']],
        'jim_received' => ['action' => 'Record CIDB temporary pass', 'icon' => 'inbox', 'modal' => 'renewal-tp',
            'text' => 'Record the date each TP came from CIDB CIMS.',
            'info' => ['The CIDB temporary pass (TP CIDB, Perakuan Pendaftaran Personel Binaan) is the slip CIDB CIMS gives once the green card renewal is paid.']],
        'tp_received' => ['action' => 'Tell the contractor', 'icon' => 'mail', 'modal' => 'renewal-tell',
            'text' => 'Tell the contractor the ePass and the passports are ready.',
            'info' => ['Email them the ePass (work permit) to download, or call them.', 'The passports are collected at the counter or sent back by reverse courier.']],
        'contractor_told' => ['action' => 'Hand over', 'icon' => 'handshake', 'modal' => 'renewal-handover',
            'text' => 'Hand the passports back to the contractor at the counter, or send them by reverse courier.'],
    ];

    /** Where a renewal from e-CLAB differs (nextActionFor()): it goes to JIM without the passports, and ends in the e-CLAB portal. */
    public const ECLAB_NEXT_ACTIONS = [
        'approved' => ['action' => 'Submit to JIM', 'icon' => 'send', 'modal' => 'renewal-jim-submit',
            'text' => 'Submit the application to JIM, then record the date.',
            'info' => ['If Immigration hold a worker up (Special Pass, Senarai Syak or details to correct), put them on hold to submit later. The others don\'t wait.']],
        'submitted' => ['action' => 'Record JIM result', 'icon' => 'stamp', 'page' => 'renewals.jim-result',
            'text' => "Record each worker's result as it comes in.",
            'info' => ['Their new permit date, or that it was not renewed.', 'A renewed permit is saved on the worker\'s record.']],
        'tp_received' => ['action' => 'Upload to e-CLAB', 'icon' => 'upload', 'modal' => 'renewal-eclab-upload',
            'text' => 'Upload the ePass and the TP to e-CLAB, then record the date.',
            'info' => ['The ePass (work permit) and the CIDB temporary pass go on the application in the e-CLAB portal, where the contractor gets them.']],
    ];

    /** How staff told the contractor the ePass is ready, for a renewal made at the counter. */
    public const TOLD_VIA = ['email' => 'Email, with the ePass', 'phone' => 'Phone call'];

    /**
     * The documents the contractor brings to the counter, as on the legacy renewal workorder: each ticked off with the
     * date received. An application from e-CLAB needs none of them (needsDocuments()).
     */
    public const REQUIRED_DOCUMENTS = [
        'passport' => 'Original passport',
        'fomema' => 'FOMEMA slip',
        'application_letter' => "Employer's application letter",
        'next_of_kin' => "Details of the worker's next of kin and relationship",
    ];

    /** What the official receipt covers, as on the legacy renewal workorder. */
    public const FEES = [
        'immigration' => ['label' => 'Jabatan Imigresen', 'description' => 'Processing fees, visa and levy'],
        'clab' => ['label' => 'CLAB', 'description' => 'Admin fees and service tax'],
        'insurance_guarantee' => ['label' => 'Insurance guarantee', 'description' => 'Insurance guarantee, stamp duty and service tax'],
        'hospitalisation' => ['label' => 'Hospitalisation insurance', 'description' => 'Foreign Worker Hospitalisation and Surgical Insurance Scheme, stamp duty'],
    ];

    /** How the passports go back to the contractor. */
    public const HANDOVER_TYPES = ['counter' => 'Normal, at the counter', 'courier' => 'Reverse courier'];

    protected function casts(): array
    {
        return [
            'submitted_at' => 'date', 'completed_at' => 'date', 'closed_at' => 'date', 'documents_received' => 'array', 'fees' => 'array',
        ];
    }

    public function contractor(): BelongsTo
    {
        return $this->belongsTo(Contractor::class);
    }

    public function workers(): HasMany
    {
        return $this->hasMany(PermitRenewalWorker::class)->orderBy('id')->chaperone('renewal');
    }

    /** Every step done or returned, in every round, oldest first. */
    public function approvalSteps(): HasMany
    {
        return $this->hasMany(PermitRenewalApprovalStep::class)->orderBy('acted_at')->orderBy('id');
    }

    /** The tracking log, newest first. */
    public function logs(): HasMany
    {
        return $this->hasMany(PermitRenewalLog::class)->latest('logged_at')->latest('id');
    }

    /** The CEO's step: the latest request to Management. */
    public function approvalRequest(): MorphOne
    {
        return $this->morphOne(ApprovalRequest::class, 'subject')->latestOfMany();
    }

    /** The workorder no., as an approval request's reference. */
    protected function referenceNo(): Attribute
    {
        return Attribute::get(fn () => $this->workorder_no);
    }

    /** "100250/12/26": the next number in the one sequence of workorders that VDR and renewals share, as in legacy. */
    public static function nextWorkorderNo(CarbonInterface $submittedAt): string
    {
        return VdrWorkorder::nextWorkorderNo($submittedAt);
    }

    public function scopeInProgress(Builder $query): Builder
    {
        return $query->whereNotIn($query->qualifyColumn('status'), self::ENDED_STAGES);
    }

    /** For the Management dashboard (as the other operations): renewals still being worked on. */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->inProgress();
    }

    /**
     * A FOLLOW_UPS key: unprocessed, a draft or waiting for Operation to process it; processing, received more than
     * PROCESSING_DAYS days ago with a worker not submitted to JIM yet (one on hold is held, not this); held, a worker on
     * hold more than HOLD_DAYS days; jim, a worker submitted to JIM more than JIM_DAYS days ago with no result yet.
     */
    public function scopeFollowUp(Builder $query, string $kind): Builder
    {
        return match ($kind) {
            'unprocessed' => $query->where(fn (Builder $q) => $q->where('permit_renewals.status', 'draft')
                ->orWhere(fn (Builder $q) => $q->where('permit_renewals.status', 'in_approval')->where('permit_renewals.approval_step', 'processed'))),
            'processing' => $query->whereDate('permit_renewals.submitted_at', '<', today()->subDays(self::PROCESSING_DAYS)->toDateString())
                ->where(fn (Builder $q) => $q->whereIn('permit_renewals.status', ['draft', 'in_approval'])
                    ->orWhere(fn (Builder $q) => $q->inProgress()->whereHas('workers', fn (Builder $w) => $w->where('stage', 'approved')->whereNull('hold_reason')))),
            'held' => $query->inProgress()->whereHas('workers', fn (Builder $w) => $w->where('stage', 'approved')->whereNotNull('hold_reason')
                ->whereDate('held_at', '<', today()->subDays(self::HOLD_DAYS)->toDateString())),
            'jim' => $query->inProgress()->whereHas('workers', fn (Builder $w) => $w->where('stage', 'submitted')
                ->whereDate('jim_submitted_at', '<', today()->subDays(self::JIM_DAYS)->toDateString())),
            default => $query,
        };
    }

    /**
     * Renewals at $stage (a STAGES key): before the CEO's approval, and once ended, the renewal's own; after it, any
     * worker's, so one held up doesn't hide the others.
     */
    public function scopeAtStage(Builder $query, string $stage): Builder
    {
        return in_array($stage, self::openWorkerStages(), true)
            ? $query->inProgress()->whereHas('workers', fn (Builder $w) => $w->where('stage', $stage))
            : $query->where('permit_renewals.status', $stage);
    }

    /** @return array<string, int> renewals at each stage (scopeAtStage(): one with workers at two stages counts at both) */
    public static function stageCounts(): array
    {
        $own = static::query()->whereNotIn('status', self::openWorkerStages())->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $workers = PermitRenewalWorker::query()
            ->join('permit_renewals', 'permit_renewals.id', '=', 'permit_renewal_workers.permit_renewal_id')
            ->whereNotIn('permit_renewals.status', self::ENDED_STAGES)->whereIn('permit_renewal_workers.stage', self::openWorkerStages())
            ->selectRaw('permit_renewal_workers.stage, count(distinct permit_renewal_workers.permit_renewal_id) as total')
            ->groupBy('permit_renewal_workers.stage')->pluck('total', 'stage');

        return $own->merge($workers)->map(fn ($total) => (int) $total)->all();
    }

    /** @return list<string> a worker's stages after the CEO's approval, before they are done */
    public static function openWorkerStages(): array
    {
        return array_values(array_diff(self::WORKER_STAGES, self::ENDED_STAGES));
    }

    /** @return list<string> the stages still being worked on, in order */
    public static function openStages(): array
    {
        return array_values(array_diff(array_keys(self::STAGES), self::ENDED_STAGES));
    }

    public function branchLabel(): string
    {
        return VdrBatch::BRANCHES[$this->branch] ?? $this->branch;
    }

    /** @return array{on: string, by: string}|null when a required document was received, and who ticked it off */
    public function documentReceived(string $key): ?array
    {
        return $this->documents_received[$key] ?? null;
    }

    /** Whether the contractor brings the required documents: only to the counter, not with an application from e-CLAB. */
    public function needsDocuments(): bool
    {
        return ! $this->isFromEclab();
    }

    /** @return list<string> the required documents not ticked off yet (none from e-CLAB) */
    public function missingDocuments(): array
    {
        return $this->needsDocuments() ? array_values(array_diff_key(self::REQUIRED_DOCUMENTS, $this->documents_received ?? [])) : [];
    }

    public function hasFee(string $key): bool
    {
        return in_array($key, $this->fees ?? [], true);
    }

    /** What receipt_no holds: the official receipt no., or from e-CLAB, the payment's ref. no. (its API sends no more of the payment). */
    public function receiptLabel(): string
    {
        return $this->isFromEclab() ? 'e-CLAB payment ref. no.' : 'Official receipt no.';
    }

    public function workorderTypeLabel(): string
    {
        return self::WORKORDER_TYPES[$this->workorder_type] ?? $this->workorder_type;
    }

    public function isSpecialPass(): bool
    {
        return $this->workorder_type === 'special_pass';
    }

    /** Whether it came from e-CLAB through its API, rather than at the counter. */
    public function isFromEclab(): bool
    {
        return $this->eclab_no !== null;
    }

    /** "e-CLAB" or "Counter": where the application came from. */
    public function channelLabel(): string
    {
        return $this->isFromEclab() ? 'e-CLAB' : 'Counter';
    }

    // ----- Workorder type -----

    /**
     * The workorder type the workers' last permit dates call for: a Special Pass if any had expired by $submittedAt.
     *
     * @param  iterable<?CarbonInterface>  $lastPermitDates
     */
    public static function workorderTypeFor(iterable $lastPermitDates, CarbonInterface $submittedAt): string
    {
        return self::expiredCount($lastPermitDates, $submittedAt) > 0 ? 'special_pass' : 'plks';
    }

    /**
     * What staff should know when $type doesn't fit the workers' last permit dates, or null. It doesn't stop the renewal.
     *
     * @param  iterable<?CarbonInterface>  $lastPermitDates
     */
    public static function workorderTypeWarning(string $type, iterable $lastPermitDates, CarbonInterface $submittedAt): ?string
    {
        $expired = self::expiredCount($lastPermitDates, $submittedAt);

        return match (true) {
            $type === 'plks' && $expired > 0 => ($expired === 1 ? "1 worker's permit" : "{$expired} workers' permits")
                .' had expired by the date submitted: a Special Pass workorder is needed.',
            $type === 'special_pass' && $expired === 0 => "No worker's permit had expired by the date submitted: a Normal/PLKS workorder may be enough.",
            default => null,
        };
    }

    /** The warning about this renewal's workorder type, from its workers' last permit dates (see workorderTypeWarning()). */
    public function typeWarning(): ?string
    {
        return self::workorderTypeWarning($this->workorder_type, $this->workers->pluck('permit_expires_at'), $this->submitted_at);
    }

    /** @param  iterable<?CarbonInterface>  $lastPermitDates */
    private static function expiredCount(iterable $lastPermitDates, CarbonInterface $submittedAt): int
    {
        return collect($lastPermitDates)->filter(fn (?CarbonInterface $date) => $date?->lt($submittedAt->copy()->startOfDay()))->count();
    }

    // ----- Workers -----

    /**
     * Workers in a renewal still being worked on: none of them can be in another.
     *
     * @return list<int>
     */
    public static function workerIdsInOpenRenewals(): array
    {
        return PermitRenewalWorker::whereNotNull('worker_id')
            ->whereHas('renewal', fn (Builder $q) => $q->inProgress())
            ->pluck('worker_id')->map(fn ($id) => (int) $id)->all();
    }

    /** The last day a permit can be valid until for e-CLAB to send its renewal to the counter. */
    public static function counterWindowEnd(): CarbonInterface
    {
        return today()->addDays(self::COUNTER_WITHIN_DAYS - 1);
    }

    /** Why $contractor can't apply for a renewal, or null: only an expired CLAB membership stops it. */
    public static function contractorProblem(?Contractor $contractor): ?string
    {
        $expiresAt = $contractor?->membership_expires_at;

        return match (true) {
            ! $contractor => null,
            $contractor->membership_status === 'expired' || ($expiresAt && $expiresAt->lt(today())) => "{$contractor->name}'s CLAB membership "
                .($expiresAt ? 'expired on '.$expiresAt->format('d M Y') : 'has expired').'. It must be renewed before a PLKS renewal can be taken.',
            default => null,
        };
    }

    /**
     * Why $worker can't be in a new renewal, or null: only a Normal worker, and not in another renewal at once. An
     * inactive worker can be renewed too (the counter form lists them when asked).
     *
     * @param  list<int>  $idsInOpenRenewals  see workerIdsInOpenRenewals()
     */
    public static function workerProblem(Worker $worker, array $idsInOpenRenewals): ?string
    {
        return match (true) {
            $worker->type !== 'normal' => 'Outsource worker',
            in_array($worker->id, $idsInOpenRenewals, true) => 'Already in a renewal',
            default => null,
        };
    }

    /** The year the new permit is for, counted from the worker's entry to Malaysia ("8" is the eighth), or null without an entry date. */
    public static function renewalYearFor(Worker $worker): ?int
    {
        return $worker->entered_at ? (int) $worker->entered_at->diffInYears($worker->permit_expires_at ?? today()) + 1 : null;
    }

    /** The year of renewal's group: Year 1–10, or Year 11–13 (a later year too: past the 13-year limit, warned about). */
    public static function yearGroupFor(?int $year): string
    {
        return match (true) {
            $year === null => 'Year not known',
            $year <= 10 => 'Year 1–10',
            default => 'Year 11–13',
        };
    }

    /**
     * One application holds workers of one nationality and one year group (CLAB's rule; legacy kept to it). Workers
     * picked across them make one application each, in the order they were picked.
     *
     * @param  iterable<Worker>  $workers
     * @return Collection<string, Collection<int, Worker>> "Myanmar · Year 1–10" => its workers
     */
    public static function applicationsFor(iterable $workers): Collection
    {
        return collect($workers)->groupBy(fn (Worker $worker) => $worker->nationality.' · '.self::yearGroupFor(self::renewalYearFor($worker)));
    }

    /**
     * The 13-year limit, when it cuts the new permit short: "Past 13-year limit", or the day it falls on before the new
     * permit ends; else null. It does not stop the renewal.
     */
    public static function workerWarning(Worker $worker): ?string
    {
        return match (true) {
            (bool) $worker->workLimitProblem() => 'Past 13-year limit',
            (bool) $worker->workLimitProblem(self::newPermitEnd($worker)) => '13-year limit '.$worker->workLimitDate()->format('d M Y'),
            default => null,
        };
    }

    /** Whether $worker's passport ends before the new permit would: a new passport may be needed. */
    public static function passportEndsFirst(Worker $worker): bool
    {
        return (bool) $worker->passport_expires_at?->lt(self::newPermitEnd($worker));
    }

    /** When the new permit would end: a year after the last one, or after today without one on record. */
    private static function newPermitEnd(Worker $worker): CarbonInterface
    {
        return ($worker->permit_expires_at ?? today())->copy()->addYearNoOverflow();
    }

    /** Add these workers as they stand now: each new permit runs a year from the last one, unless staff change it. */
    public function addWorkers(iterable $workers): void
    {
        $workers = collect($workers);
        // A Special Pass pending or in force is linked, so it isn't missed (the user, 19 Dec 2026)
        $openPasses = SpecialPass::openFor($workers->pluck('id'));

        foreach ($workers as $worker) {
            $this->workers()->create([
                'worker_id' => $worker->id,
                'special_pass_id' => $openPasses->get($worker->id)?->id,
                'name' => $worker->name,
                'passport_no' => $worker->passport_no,
                'nationality' => $worker->nationality,
                'date_of_birth' => $worker->date_of_birth,
                'next_of_kin_name' => $worker->next_of_kin_name,
                'next_of_kin_relationship' => $worker->next_of_kin_relationship,
                'permit_no' => $worker->permit_no,
                'permit_expires_at' => $worker->permit_expires_at,
                // Without a permit date on record, a year from today until staff key in the one in the passport
                'new_permit_expires_at' => ($worker->permit_expires_at ?? today())->copy()->addYearNoOverflow(),
                'renewal_year' => self::renewalYearFor($worker),
            ]);
        }

        $this->update(['workers_count' => $this->workers()->count()]);
    }

    /**
     * Take a worker out of the draft. One still Renewal In-Progress gets the substatus and status staff chose, or else
     * the ones they had before (PermitRenewalWorker::putBackStatus).
     */
    public function removeWorker(PermitRenewalWorker $worker, User $by, ?string $substatus = null, ?string $status = null): void
    {
        abort_unless($this->isDraft() && $worker->permit_renewal_id === $this->id, 400);

        DB::transaction(function () use ($worker, $by, $substatus, $status) {
            $worker->putBackStatus("Taken out of PLKS renewal {$this->workorder_no}.", $by->name, $substatus, $status);
            $worker->delete();
            $this->update(['workers_count' => $this->workers()->count()]);
            PermitRenewalLog::event($this, "Took {$worker->name} ({$worker->passport_no}) out of the application.", $by->name);
        });
    }

    // ----- After the CEO's approval: each worker goes on alone -----

    /** Whether it is past the CEO's approval and not finished: its workers are going through JIM. */
    public function isAfterApproval(): bool
    {
        return in_array($this->status, self::openWorkerStages(), true);
    }

    /** What staff record next for the workers at $stage (NEXT_ACTIONS, or ECLAB_NEXT_ACTIONS from e-CLAB), or null. */
    public function nextActionFor(string $stage): ?array
    {
        return ($this->isFromEclab() ? self::ECLAB_NEXT_ACTIONS[$stage] ?? null : null) ?? self::NEXT_ACTIONS[$stage] ?? null;
    }

    /**
     * What staff record next: for each stage some workers are at, earliest first, its action and those workers; the
     * workers on hold apart (held), as they wait for Immigration.
     *
     * @return list<array{stage: string, action: string, icon: string, text: string, info?: list<string>, modal?: string, page?: string, workers: Collection<int, PermitRenewalWorker>, held: Collection<int, PermitRenewalWorker>}>
     */
    public function pendingSteps(): array
    {
        if (! $this->isAfterApproval()) {
            return [];
        }

        return collect(self::openWorkerStages())
            ->map(fn (string $stage) => [$stage, $this->workers->where('stage', $stage), $this->nextActionFor($stage)])
            ->filter(fn (array $step) => $step[1]->isNotEmpty() && $step[2])
            ->map(fn (array $step) => $step[2] + [
                'stage' => $step[0],
                'workers' => $step[1]->reject->isOnHold()->values(),
                'held' => $step[1]->filter->isOnHold()->values(),
            ])->values()->all();
    }

    /**
     * To Immigration (JIM): the workers in $submitIds go (with their passports from the counter); every other worker
     * still to submit stays, on hold for the reason in $holds, to submit once Immigration let them. A worker submitted
     * keeps the hold they had, as history. A worker newly on hold for a Special Pass gets one (applyForSpecialPass()):
     * the pass they have, or else an application for $specialPassReason.
     *
     * @param  list<int|string>  $submitIds  renewal worker IDs
     * @param  array<int, string>  $holds  renewal worker ID => HOLD_REASONS key, for each of the others
     */
    public function submitToJim(User $by, CarbonInterface $on, ?string $note, array $submitIds, array $holds, ?string $specialPassReason = null): void
    {
        $this->load('workers');
        $waiting = $this->workers->where('stage', 'approved')->keyBy('id');
        $submitIds = array_map('intval', $submitIds);
        $held = $waiting->except($submitIds);
        abort_unless($waiting->isNotEmpty() && array_diff($submitIds, $waiting->keys()->all()) === []
            && $held->every(fn (PermitRenewalWorker $worker) => isset(self::HOLD_REASONS[$holds[$worker->id] ?? ''])), 400);
        $note = trim((string) $note) ?: null;
        $submitted = $waiting->only($submitIds);
        $forSpecialPass = self::newlyHeldForSpecialPass($held, $holds);

        DB::transaction(function () use ($by, $on, $note, $holds, $submitted, $held, $forSpecialPass, $specialPassReason) {
            foreach ($submitted as $worker) {
                $worker->update(['stage' => 'submitted', 'jim_submitted_at' => $on, 'jim_submitted_by' => $by->name, 'jim_submission_note' => $note]);
            }
            foreach ($held as $worker) {
                if ($worker->hold_reason !== $holds[$worker->id]) {
                    $worker->update(['hold_reason' => $holds[$worker->id], 'held_at' => $worker->held_at ?? $on, 'held_by' => $by->name]);
                }
            }

            $this->syncStage($by, $on, implode(' ', array_filter([
                $submitted->isNotEmpty() ? 'Submitted to JIM'.$this->forWhom($submitted).'.' : null,
                $held->isNotEmpty() ? 'On hold: '.$held->map(fn (PermitRenewalWorker $w) => "{$w->name} (".self::HOLD_REASONS[$holds[$w->id]].')')->join(', ').'.' : null,
                $note,
            ])));

            if ($forSpecialPass->isNotEmpty()) {
                $this->applyForSpecialPass($forSpecialPass, $specialPassReason, $on, $by);
            }
        });
    }

    /**
     * Those of the $held workers put on hold for a Special Pass now (not already on hold for one).
     *
     * @param  Collection<int, PermitRenewalWorker>  $held
     * @param  array<int, string>  $holds  renewal worker ID => HOLD_REASONS key
     * @return Collection<int, PermitRenewalWorker>
     */
    public static function newlyHeldForSpecialPass(Collection $held, array $holds): Collection
    {
        return $held->filter(fn (PermitRenewalWorker $worker) => ($holds[$worker->id] ?? null) === 'special_pass' && $worker->hold_reason !== 'special_pass')->values();
    }

    /**
     * Those of these workers with no Special Pass pending or in force, linked or not: one is to be applied for.
     *
     * @param  Collection<int, PermitRenewalWorker>  $workers
     * @return Collection<int, PermitRenewalWorker>
     */
    public static function withoutSpecialPass(Collection $workers): Collection
    {
        $open = SpecialPass::openFor($workers->pluck('worker_id'));

        return $workers->reject(fn (PermitRenewalWorker $worker) => $worker->hasOpenSpecialPass() || $open->has($worker->worker_id))->values();
    }

    /**
     * A Special Pass for these workers (the user, 19 Dec 2026), when staff learn a worker needs one, before or after the
     * CEO's approval. A worker already with one pending or in force is linked to it. The others go on one application
     * for the contractor, for $reason, which is sent to the CEO like one made in the contractor's Special Pass tab, and
     * each is linked to their pass. Returns the new application, if one was made.
     *
     * @param  Collection<int, PermitRenewalWorker>  $workers
     */
    public function applyForSpecialPass(Collection $workers, ?string $reason, CarbonInterface $on, User $by): ?SpecialPassApplication
    {
        $workers = $workers->reject(fn (PermitRenewalWorker $worker) => $worker->hasOpenSpecialPass())->values();
        $open = SpecialPass::openFor($workers->pluck('worker_id'));
        [$linking, $applying] = $workers->partition(fn (PermitRenewalWorker $worker) => $open->has($worker->worker_id));
        $reason = trim((string) $reason);
        abort_if($applying->isNotEmpty() && $reason === '', 400);

        return DB::transaction(function () use ($linking, $applying, $open, $reason, $on, $by) {
            foreach ($linking as $worker) {
                $worker->update(['special_pass_id' => $open[$worker->worker_id]->id]);
                PermitRenewalLog::event($this, "Linked {$worker->name} to their Special Pass {$open[$worker->worker_id]->application->reference_no}.", $by->name);
            }

            if ($applying->isEmpty()) {
                return null;
            }

            $application = $this->contractor->specialPassApplications()->create([
                'reason' => $reason,
                'applied_at' => $on->copy()->startOfDay(),
                'applied_by' => $by->name,
            ]);
            foreach ($applying as $worker) {
                $pass = $application->passes()->create([
                    'contractor_id' => $this->contractor_id,
                    'worker_id' => $worker->worker_id,
                    'worker_name' => $worker->name,
                    'passport_no' => $worker->passport_no,
                    'nationality' => $worker->nationality,
                ]);
                $worker->update(['special_pass_id' => $pass->id]);
            }

            ApprovalRequest::submit($application, $by);
            $application->refresh();
            PermitRenewalLog::event($this, "Applied for a Special Pass for {$applying->pluck('name')->join(', ', ' and ')} ({$application->reference_no}): {$reason}. Sent to the CEO for approval.", $by->name);

            return $application;
        });
    }

    /**
     * JIM's result for the workers in $results, as it comes back (the others stay with JIM): renewed until a new date, or
     * not renewed (with why). A renewed permit is saved on the worker's record, with the new passport if one was given,
     * and the worker is Hired, whatever their substatus was. A worker not renewed, still Renewal In-Progress, gets the
     * substatus and status staff chose, or else the ones they had before the renewal (see leaveWithoutPermit()).
     *
     * @param  array<int, array{renewed: bool, expires_at: ?string, note: ?string, substatus?: ?string, status?: ?string}>  $results  by renewal worker ID
     */
    public function recordJimResult(User $by, CarbonInterface $on, ?string $refNo, array $results): void
    {
        $this->load('workers.labourWorker');
        $withJim = $this->workers->where('stage', 'submitted')->keyBy('id');
        abort_unless($results !== [] && array_diff(array_keys($results), $withJim->keys()->all()) === [], 400);
        $refNo = trim((string) $refNo) ?: null;

        DB::transaction(function () use ($by, $on, $refNo, $results, $withJim) {
            foreach ($results as $id => $result) {
                $worker = $withJim[$id];
                $received = ['jim_received_at' => $on, 'jim_received_by' => $by->name, 'jim_ref_no' => $refNo];

                if (! $result['renewed']) {
                    $worker->update($received + ['outcome' => 'not_renewed', 'outcome_note' => trim((string) $result['note'])] + $this->leaveWithoutPermit($by, $on));
                    $worker->putBackStatus("Not renewed by JIM in PLKS renewal {$this->workorder_no}.", $by->name, $result['substatus'] ?? null, $result['status'] ?? null);

                    continue;
                }

                $worker->update($received + ['stage' => 'jim_received', 'outcome' => 'renewed', 'new_permit_expires_at' => $result['expires_at'], 'outcome_note' => null]);
                if ($labour = $worker->labourWorker) {
                    $labour->update(['permit_expires_at' => $result['expires_at']] + ($worker->new_passport_no ? [
                        'old_passport_no' => $labour->passport_no,
                        'passport_no' => $worker->new_passport_no,
                        'passport_expires_at' => $worker->new_passport_expires_at ?? $labour->passport_expires_at,
                    ] : []));
                    if ($labour->substatus !== 'Hired' || $labour->status !== 'active') {
                        $labour->changeSubstatus('Hired', "Work permit renewed by PLKS renewal {$this->workorder_no}.", $by->name);
                    }
                }
            }

            $renewed = count(array_filter($results, fn (array $result) => $result['renewed']));
            $this->syncStage($by, $on, "Received from JIM: {$renewed} of ".count($results).' '.str('permit')->plural(count($results)).' renewed.'.($refNo ? " Ref. no. {$refNo}." : ''));
        });
    }

    /**
     * The CIDB temporary pass (TP CIDB) is in for the workers renewed in $ids.
     *
     * @param  list<int|string>  $ids  renewal worker IDs
     */
    public function recordTp(User $by, CarbonInterface $on, array $ids): void
    {
        $workers = $this->workersAt('jim_received', $ids);

        DB::transaction(function () use ($by, $on, $workers) {
            $workers->each->update(['stage' => 'tp_received', 'tp_received_at' => $on, 'tp_received_by' => $by->name]);
            $this->syncStage($by, $on, 'CIDB temporary pass (TP CIDB) received'.$this->forWhom($workers).'.');
        });
    }

    /**
     * From e-CLAB: the ePass and the temporary pass are uploaded to the e-CLAB portal for the workers in $ids, who are done.
     *
     * @param  list<int|string>  $ids  renewal worker IDs
     */
    public function uploadToEclab(User $by, CarbonInterface $on, array $ids): void
    {
        abort_unless($this->isFromEclab(), 400);
        $workers = $this->workersAt('tp_received', $ids);

        DB::transaction(function () use ($by, $on, $workers) {
            $workers->each->update(['stage' => 'completed', 'completed_at' => $on, 'completed_by' => $by->name]);
            $this->syncStage($by, $on, "ePass and CIDB temporary pass uploaded to e-CLAB ({$this->eclab_no})".$this->forWhom($workers).'.');
        });
    }

    /**
     * At the counter: the contractor is told the ePass is ready (emailed to them, or by phone) and the passports of the
     * workers in $ids are ready to collect.
     *
     * @param  list<int|string>  $ids  renewal worker IDs
     */
    public function tellContractor(User $by, CarbonInterface $on, string $via, array $ids): void
    {
        abort_unless(! $this->isFromEclab() && isset(self::TOLD_VIA[$via]), 400);
        $workers = $this->workersAt('tp_received', $ids);

        DB::transaction(function () use ($by, $on, $via, $workers) {
            $workers->each->update(['stage' => 'contractor_told', 'contractor_told_at' => $on, 'contractor_told_by' => $by->name, 'contractor_told_via' => $via]);
            $this->syncStage($by, $on, ($via === 'email' ? 'ePass emailed to the contractor' : 'Contractor told by phone the ePass is ready')
                .$this->forWhom($workers).'. Passports ready to collect.');
        });
    }

    /**
     * At the counter, once the contractor is told: the passports of the workers in $ids go back to them, who are done.
     *
     * @param  list<int|string>  $ids  renewal worker IDs
     */
    public function handOver(User $by, CarbonInterface $on, string $type, ?string $trackingNo, array $ids): void
    {
        abort_unless(isset(self::HANDOVER_TYPES[$type]), 400);
        $workers = $this->workersAt('contractor_told', $ids);
        $trackingNo = $type === 'courier' ? (trim((string) $trackingNo) ?: null) : null;

        DB::transaction(function () use ($by, $on, $type, $trackingNo, $workers) {
            $workers->each->update(['stage' => 'completed', 'completed_at' => $on, 'completed_by' => $by->name, 'handover_type' => $type, 'courier_tracking_no' => $trackingNo]);
            $this->syncStage($by, $on, ($type === 'courier' ? 'Passports sent back by reverse courier'.($trackingNo ? " ({$trackingNo})" : '') : 'Passports handed back at the counter')
                .$this->forWhom($workers).'.');
        });
    }

    /**
     * A worker still to submit who won't go to JIM (Immigration keep them held up, say): out of the renewal without a
     * new permit, with why; their status as for a permit not renewed.
     */
    public function leaveOut(PermitRenewalWorker $worker, User $by, string $reason, ?string $substatus = null, ?string $status = null): void
    {
        abort_unless($this->isAfterApproval() && $worker->permit_renewal_id === $this->id && $worker->stage === 'approved', 400);
        $reason = trim($reason);

        DB::transaction(function () use ($worker, $by, $reason, $substatus, $status) {
            $worker->update(['outcome' => 'not_submitted', 'outcome_note' => $reason] + $this->leaveWithoutPermit($by, today()));
            $worker->putBackStatus("Not submitted to JIM in PLKS renewal {$this->workorder_no}.", $by->name, $substatus, $status);
            $this->syncStage($by, today(), "{$worker->name} ({$worker->passport_no}) will not be submitted to JIM: {$reason}");
        });
    }

    /**
     * Out without a new permit there is no temporary pass: at the counter the passport still goes back (the contractor
     * is told next); from e-CLAB the worker is done.
     *
     * @return array<string, mixed> the worker's columns
     */
    private function leaveWithoutPermit(User $by, CarbonInterface $on): array
    {
        return $this->isFromEclab() ? ['stage' => 'completed', 'completed_at' => $on, 'completed_by' => $by->name] : ['stage' => 'tp_received'];
    }

    /**
     * The workers in $ids, every one at $stage (else a 400).
     *
     * @param  list<int|string>  $ids  renewal worker IDs
     * @return Collection<int, PermitRenewalWorker>
     */
    private function workersAt(string $stage, array $ids): Collection
    {
        $this->load('workers');
        $workers = $this->workers->where('stage', $stage)->whereIn('id', array_map('intval', $ids))->values();
        abort_unless($ids !== [] && $workers->count() === count(array_unique($ids)), 400);

        return $workers;
    }

    /** " for Aung Min and Kyaw Zin", or " for 5 workers": nothing when it is every worker in the renewal. */
    private function forWhom(Collection $workers): string
    {
        return match (true) {
            $workers->count() === $this->workers->count() => '',
            $workers->count() <= 3 => ' for '.$workers->pluck('name')->join(', ', ' and '),
            default => " for {$workers->count()} workers",
        };
    }

    /**
     * After a step for some workers, with $event on the tracking log: the renewal is at its least advanced worker's stage,
     * those on hold left out so it shows where the others are (approved if only they are left), and complete once every
     * worker is done.
     */
    private function syncStage(User $by, CarbonInterface $on, string $event): void
    {
        $this->load('workers');
        $going = $this->workers->reject->isOnHold();
        $stage = collect(self::openWorkerStages())->first(fn (string $stage) => $going->contains('stage', $stage))
            ?? ($this->workers->contains->isOnHold() ? 'approved' : 'completed');
        $renewed = $this->workers->whereNotNull('outcome')->isNotEmpty() ? $this->workers->where('outcome', 'renewed')->count() : null;

        if ($stage === 'completed') {
            $this->update(['status' => 'completed', 'completed_at' => $on, 'completed_by' => $by->name, 'renewed_count' => $renewed]);
            $this->endWith("{$event} Renewal completed.", $by);

            return;
        }

        $this->update(['status' => $stage, 'renewed_count' => $renewed]);
        PermitRenewalLog::event($this, $event, $by->name);
    }

    /** Before any worker goes to JIM (in approval, a step returns it first). */
    public function canClose(): bool
    {
        return $this->isDraft() || ($this->status === 'approved' && $this->workers->every(fn (PermitRenewalWorker $w) => $w->stage === 'approved' && ! $w->outcome));
    }

    /** Closed before it goes to JIM: its workers can be in another renewal. Their status stays as it is. */
    public function close(User $by, string $reason, CarbonInterface $on): void
    {
        abort_unless($this->canClose(), 400);
        $reason = trim($reason);

        DB::transaction(function () use ($by, $reason, $on) {
            $this->update(['status' => 'closed', 'closed_at' => $on, 'close_reason' => $reason, 'approval_step' => null]);
            $this->endWith("Application closed: {$reason}", $by);
        });
    }

    /** The step that ends the renewal: kept on the tracking log, and the renewal is ticked as done (CanBeMarkedDone). */
    private function endWith(string $event, User $by): void
    {
        PermitRenewalLog::event($this, $event, $by->name);
        $this->closeOff($by, $event);
    }

    // ----- Approval chain (HasApprovalChain) -----

    /** Why the draft can't be sent for approval, or null. */
    public function sendProblem(): ?string
    {
        $missing = $this->missingDocuments();

        return match (true) {
            ! $this->isDraft() => 'Only a draft can be sent for approval.',
            (bool) self::contractorProblem($this->contractor) => self::contractorProblem($this->contractor),
            $this->workers()->doesntExist() => 'The application has no workers.',
            $missing !== [] => $this->documentsProblem(),
            trim((string) $this->receipt_no) === '' => 'Key in the '.lcfirst($this->receiptLabel()).' first.',
            default => null,
        };
    }

    /** The required documents still to tick off, as sendProblem() gives them, or null. */
    public function documentsProblem(): ?string
    {
        $missing = $this->missingDocuments();

        return $missing ? 'Tick off the required documents first: '.implode(', ', $missing).'.' : null;
    }

    public function approvalName(): string
    {
        return "PLKS renewal {$this->workorder_no}";
    }

    /** Completed or closed: it is ticked as done. */
    public function hasEnded(): bool
    {
        return in_array($this->status, self::ENDED_STAGES, true);
    }

    public function doneName(): string
    {
        return $this->approvalName();
    }

    /** @return array{by: ?string, at: ?CarbonInterface, remark: ?string} */
    protected function endingStep(): array
    {
        $event = $this->logs()->where('kind', 'event')->first();

        return ['by' => $event?->attend_by, 'at' => $event?->logged_at, 'remark' => $event?->remarks];
    }

    protected function logDone(string $text, string $by): void
    {
        $this->logEvent($text, $by);
    }

    /** "2 workers of Mega Bina Sdn. Bhd. (workorder 100250/12/26, Special Pass)." */
    public function summaryLine(): string
    {
        $count = $this->workers()->count();

        return $count.' '.str('worker')->plural($count).' of '.$this->contractor->name.' (workorder '.$this->workorder_no.($this->isSpecialPass() ? ', Special Pass' : '').').';
    }

    /**
     * Processed by Operation: whoever processed it is its person in charge, and every worker in it Renewal In-Progress
     * from now. Approved by the CEO: each worker goes on alone, first to JIM.
     */
    protected function stepDone(string $step, User $by): void
    {
        if ($step === 'processed') {
            $this->update(['person_in_charge' => $by->name]);
            foreach ($this->workers()->with('labourWorker')->get() as $worker) {
                $worker->markInProgress($this->approvalName(), $by->name);
            }
        }
        if ($step === 'ceo_approved') {
            $this->workers()->update(['stage' => 'approved']);
        }
    }

    protected function approvedNext(): string
    {
        return 'Next: submit it to JIM.';
    }

    protected function logEvent(string $remarks, string $by): void
    {
        PermitRenewalLog::event($this, $remarks, $by);
    }

    protected function approvalNotice(string $title, string $text, string $color): Notification
    {
        return new PermitRenewalNotice($this, $title, $text, $color);
    }

    protected function noticesAboutThis(): Builder
    {
        return DatabaseNotification::query()->where('type', PermitRenewalNotice::class)->where('data->permit_renewal_id', $this->id);
    }
}
