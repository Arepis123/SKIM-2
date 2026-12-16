<?php

namespace App\Models;

use App\Models\Concerns\CanBeMarkedDone;
use App\Models\Concerns\HasApprovalChain;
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
 * HasApprovalChain). Once the CEO approves, staff submit it to Immigration (JIM), record JIM's result for each worker (a
 * renewed permit is saved on the worker's record) and record the CIDB temporary pass. How it ends depends on where it came
 * from (nextAction()): from e-CLAB, staff upload the ePass and the temporary pass to the e-CLAB portal, which completes it;
 * at the counter, staff tell the contractor the ePass is ready (by email, with the ePass, or by phone), then hand the
 * passports back (at the counter or by reverse courier), which completes it. Until it goes to JIM, staff can close it.
 */
class PermitRenewal extends Model
{
    use CanBeMarkedDone, HasApprovalChain;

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

    /** Renewals to follow up, as the legacy renewal dashboard counted them (scopeFollowUp()). */
    public const FOLLOW_UPS = [
        'unprocessed' => 'Not processed yet',
        'processing' => 'Not with JIM after '.self::PROCESSING_DAYS.' days',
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
     * position: the staff position whose step it is (User::POSITIONS); the CEO's step is Management's.
     */
    public const APPROVAL_STEPS = [
        'received' => ['label' => 'Received by Operation', 'holder' => 'Operation', 'position' => 'operation', 'action' => 'Receive'],
        'processed' => ['label' => 'Processed by Operation', 'holder' => 'Operation', 'position' => 'operation', 'action' => 'Mark as processed'],
        'finance_verified' => ['label' => 'Verified by Finance', 'holder' => 'Finance', 'position' => 'finance', 'action' => 'Verify'],
        'hou_verified' => ['label' => 'Verified by HOU Operation', 'holder' => 'HOU Operation', 'position' => 'hou_operation', 'action' => 'Verify'],
        'ceo_approved' => ['label' => 'Approved by CEO', 'holder' => 'the CEO', 'position' => null, 'action' => 'Approve'],
    ];

    /**
     * The workorder type, as on the legacy renewal workorder. A Special Pass is needed when a worker's permit had already
     * expired when the renewal was applied for; JIM still renews the permit for a year.
     */
    public const WORKORDER_TYPES = ['plks' => 'Normal/PLKS', 'special_pass' => 'Special Pass'];

    /** Stages a renewal ends in. */
    public const ENDED_STAGES = ['completed', 'closed'];

    /**
     * After the CEO's approval: what staff record next at each stage (for e-CLAB, see ECLAB_NEXT_ACTIONS), in a modal on the
     * renewal page, or on a page of its own (the route named by 'page').
     */
    public const NEXT_ACTIONS = [
        'approved' => ['action' => 'Submit to JIM', 'icon' => 'send', 'modal' => 'renewal-jim-submit',
            'text' => 'Take the application and the passports to Immigration (JIM), then record the date.'],
        'submitted' => ['action' => 'Record JIM result', 'icon' => 'stamp', 'page' => 'renewals.jim-result',
            'text' => "Once the passports are back from JIM, record each worker's new permit date, or that it was not renewed. A renewed permit is saved on the worker's record."],
        'jim_received' => ['action' => 'Record CIDB temporary pass', 'icon' => 'inbox', 'modal' => 'renewal-tp',
            'text' => 'The CIDB temporary pass (TP CIDB, Perakuan Pendaftaran Personel Binaan) is the slip CIDB CIMS gives once the green card renewal is paid. Record the date it was received.'],
        'tp_received' => ['action' => 'Tell the contractor', 'icon' => 'mail', 'modal' => 'renewal-tell',
            'text' => 'Email the contractor the ePass (work permit), which they download from the email, or call them. Tell them the passports are ready to collect at the counter, or to be sent by reverse courier.'],
        'contractor_told' => ['action' => 'Hand over', 'icon' => 'handshake', 'modal' => 'renewal-handover',
            'text' => 'Hand the passports back to the contractor at the counter, or send them by reverse courier. The renewal is then complete.'],
    ];

    /** Where a renewal from e-CLAB differs (nextAction()): it goes to JIM without the passports, and ends in the e-CLAB portal. */
    public const ECLAB_NEXT_ACTIONS = [
        'approved' => ['action' => 'Submit to JIM', 'icon' => 'send', 'modal' => 'renewal-jim-submit',
            'text' => 'Submit the application to Immigration (JIM), then record the date.'],
        'submitted' => ['action' => 'Record JIM result', 'icon' => 'stamp', 'page' => 'renewals.jim-result',
            'text' => "Once JIM's result is in, record each worker's new permit date, or that it was not renewed. A renewed permit is saved on the worker's record."],
        'tp_received' => ['action' => 'Upload to e-CLAB', 'icon' => 'upload', 'modal' => 'renewal-eclab-upload',
            'text' => 'Upload the ePass (work permit) and the CIDB temporary pass to the application in the e-CLAB portal, then record the date. The renewal is then complete.'],
    ];

    /** How staff told the contractor the ePass is ready, for a renewal made at the counter. */
    public const TOLD_VIA = ['email' => 'Email, with the ePass', 'phone' => 'Phone call'];

    /** Stages a renewal can be closed at: before it goes to JIM (in approval, a step returns it first). */
    public const CLOSABLE_STAGES = ['draft', 'approved'];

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
        'insurance_guarantee' => ['label' => 'Insurance', 'description' => 'Insurance guarantee, stamp duty and service tax'],
        'hospitalisation' => ['label' => 'Insurance', 'description' => 'Foreign Worker Hospitalisation and Surgical Insurance Scheme, stamp duty'],
    ];

    /** How the passports go back to the contractor. */
    public const HANDOVER_TYPES = ['counter' => 'Normal, at the counter', 'courier' => 'Reverse courier'];

    protected function casts(): array
    {
        return [
            'submitted_at' => 'date', 'jim_submitted_at' => 'date', 'jim_received_at' => 'date', 'tp_received_at' => 'date',
            'contractor_told_at' => 'date', 'completed_at' => 'date', 'closed_at' => 'date', 'documents_received' => 'array', 'fees' => 'array',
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
     * A FOLLOW_UPS key: unprocessed, a draft or waiting for Operation to receive or process it; processing, received
     * more than PROCESSING_DAYS days ago and not submitted to JIM yet; jim, submitted to JIM more than JIM_DAYS days ago
     * with no result yet.
     */
    public function scopeFollowUp(Builder $query, string $kind): Builder
    {
        return match ($kind) {
            'unprocessed' => $query->where(fn (Builder $q) => $q->where('permit_renewals.status', 'draft')
                ->orWhere(fn (Builder $q) => $q->where('permit_renewals.status', 'in_approval')->whereIn('permit_renewals.approval_step', ['received', 'processed']))),
            'processing' => $query->whereIn('permit_renewals.status', ['draft', 'in_approval', 'approved'])
                ->whereDate('permit_renewals.submitted_at', '<', today()->subDays(self::PROCESSING_DAYS)->toDateString()),
            'jim' => $query->where('permit_renewals.status', 'submitted')
                ->whereDate('permit_renewals.jim_submitted_at', '<', today()->subDays(self::JIM_DAYS)->toDateString()),
            default => $query,
        };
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

    public function handoverTypeLabel(): ?string
    {
        return self::HANDOVER_TYPES[$this->handover_type] ?? null;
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
     * Why $worker can't be in a new renewal, or null: only an active Normal worker, and not in another renewal at once.
     *
     * @param  list<int>  $idsInOpenRenewals  see workerIdsInOpenRenewals()
     */
    public static function workerProblem(Worker $worker, array $idsInOpenRenewals): ?string
    {
        return match (true) {
            $worker->status !== 'active' => 'Not active',
            $worker->type !== 'normal' => 'Outsource worker',
            in_array($worker->id, $idsInOpenRenewals, true) => 'Already in a renewal',
            default => null,
        };
    }

    /** What staff should know about $worker before renewing, or null. It does not stop the renewal. */
    public static function workerWarning(Worker $worker): ?string
    {
        $newPermit = ($worker->permit_expires_at ?? today())->copy()->addYearNoOverflow();

        return match (true) {
            ! $worker->permit_expires_at => 'No permit date on record: key it in from the passport',
            (bool) $worker->workLimitProblem() => $worker->workLimitProblem(),
            (bool) $worker->workLimitProblem($newPermit) => '13-year limit on '.$worker->workLimitDate()->format('d M Y').', before the new permit ends',
            $worker->passport_expires_at && $worker->passport_expires_at->lt($newPermit) => 'Passport ends '.$worker->passport_expires_at->format('d M Y').', before the new permit: a new passport may be needed',
            default => null,
        };
    }

    /** Add these workers as they stand now: each new permit runs a year from the last one, unless staff change it. */
    public function addWorkers(iterable $workers): void
    {
        foreach ($workers as $worker) {
            $this->workers()->create([
                'worker_id' => $worker->id,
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
                // The year the new permit is for, counted from the worker's entry to Malaysia: "8" is the eighth
                'renewal_year' => $worker->entered_at ? (int) $worker->entered_at->diffInYears($worker->permit_expires_at ?? today()) + 1 : null,
            ]);
        }

        $this->update(['workers_count' => $this->workers()->count()]);
    }

    /** Take a worker out of the draft. */
    public function removeWorker(PermitRenewalWorker $worker, User $by): void
    {
        abort_unless($this->isDraft() && $worker->permit_renewal_id === $this->id, 400);

        DB::transaction(function () use ($worker, $by) {
            $worker->delete();
            $this->update(['workers_count' => $this->workers()->count()]);
            PermitRenewalLog::event($this, "Took {$worker->name} ({$worker->passport_no}) out of the application.", $by->name);
        });
    }

    // ----- After the CEO's approval -----

    /** What staff record next, at a stage after the CEO's approval (NEXT_ACTIONS, or ECLAB_NEXT_ACTIONS from e-CLAB), or null. */
    public function nextAction(): ?array
    {
        return ($this->isFromEclab() ? self::ECLAB_NEXT_ACTIONS[$this->status] ?? null : null) ?? self::NEXT_ACTIONS[$this->status] ?? null;
    }

    /** Taken to Immigration (JIM) with the passports. */
    public function submitToJim(User $by, CarbonInterface $on, ?string $note): void
    {
        abort_unless($this->status === 'approved', 400);
        $note = trim((string) $note) ?: null;

        DB::transaction(function () use ($by, $on, $note) {
            $this->update(['status' => 'submitted', 'jim_submitted_at' => $on, 'jim_submitted_by' => $by->name, 'jim_submission_note' => $note]);
            PermitRenewalLog::event($this, 'Submitted to JIM.'.($note ? " {$note}" : ''), $by->name);
        });
    }

    /**
     * JIM's result, back with the passports: for each worker, renewed until a new date, or not renewed (with why).
     * A renewed permit is saved on the worker's record, with the new passport if one was given; a worker who was
     * Permit Expired is Hired again.
     *
     * @param  array<int, array{renewed: bool, expires_at: ?string, note: ?string}>  $results  by renewal worker ID
     */
    public function recordJimResult(User $by, CarbonInterface $on, ?string $refNo, array $results): void
    {
        abort_unless($this->status === 'submitted', 400);
        $refNo = trim((string) $refNo) ?: null;

        DB::transaction(function () use ($by, $on, $refNo, $results) {
            foreach ($this->workers as $worker) {
                $result = $results[$worker->id];
                $worker->update($result['renewed']
                    ? ['outcome' => 'renewed', 'new_permit_expires_at' => $result['expires_at'], 'outcome_note' => null]
                    : ['outcome' => 'not_renewed', 'outcome_note' => trim((string) $result['note'])]);

                if ($result['renewed'] && $labour = $worker->labourWorker) {
                    $labour->update(['permit_expires_at' => $result['expires_at']] + ($worker->new_passport_no ? [
                        'old_passport_no' => $labour->passport_no,
                        'passport_no' => $worker->new_passport_no,
                        'passport_expires_at' => $worker->new_passport_expires_at ?? $labour->passport_expires_at,
                    ] : []));
                    if ($labour->substatus === 'Permit Expired') {
                        $labour->changeSubstatus('Hired', "Work permit renewed by PLKS renewal {$this->workorder_no}.", $by->name);
                    }
                }
            }

            $renewed = $this->workers->where('outcome', 'renewed')->count();
            $total = $this->workers->count();
            $this->update(['status' => 'jim_received', 'jim_received_at' => $on, 'jim_received_by' => $by->name, 'jim_ref_no' => $refNo, 'renewed_count' => $renewed]);
            PermitRenewalLog::event($this, "Received from JIM: {$renewed} of {$total} ".str('permit')->plural($total).' renewed.'.($refNo ? " Ref. no. {$refNo}." : ''), $by->name);
        });
    }

    /** The CIDB temporary pass (TP CIDB) is in. */
    public function recordTp(User $by, CarbonInterface $on): void
    {
        abort_unless($this->status === 'jim_received', 400);

        DB::transaction(function () use ($by, $on) {
            $this->update(['status' => 'tp_received', 'tp_received_at' => $on, 'tp_received_by' => $by->name]);
            PermitRenewalLog::event($this, 'CIDB temporary pass (TP CIDB) received.', $by->name);
        });
    }

    /** From e-CLAB: the ePass and the temporary pass are uploaded to the e-CLAB portal, which completes the renewal. */
    public function uploadToEclab(User $by, CarbonInterface $on): void
    {
        abort_unless($this->status === 'tp_received' && $this->isFromEclab(), 400);

        DB::transaction(function () use ($by, $on) {
            $this->update(['status' => 'completed', 'completed_at' => $on, 'completed_by' => $by->name]);
            $this->endWith("ePass and CIDB temporary pass uploaded to e-CLAB ({$this->eclab_no}). Renewal completed.", $by);
        });
    }

    /** At the counter: the contractor is told the ePass is ready (emailed to them, or by phone) and the passports are ready to collect. */
    public function tellContractor(User $by, CarbonInterface $on, string $via): void
    {
        abort_unless($this->status === 'tp_received' && ! $this->isFromEclab() && isset(self::TOLD_VIA[$via]), 400);

        DB::transaction(function () use ($by, $on, $via) {
            $this->update(['status' => 'contractor_told', 'contractor_told_at' => $on, 'contractor_told_by' => $by->name, 'contractor_told_via' => $via]);
            PermitRenewalLog::event($this, ($via === 'email' ? 'ePass emailed to the contractor' : 'Contractor told by phone the ePass is ready').'. Passports ready to collect.', $by->name);
        });
    }

    public function toldViaLabel(): ?string
    {
        return self::TOLD_VIA[$this->contractor_told_via] ?? null;
    }

    /** At the counter, once the contractor is told: the passports go back to them, which completes the renewal. */
    public function handOver(User $by, CarbonInterface $on, string $type, ?string $trackingNo): void
    {
        abort_unless($this->status === 'contractor_told' && isset(self::HANDOVER_TYPES[$type]), 400);
        $trackingNo = $type === 'courier' ? (trim((string) $trackingNo) ?: null) : null;

        DB::transaction(function () use ($by, $on, $type, $trackingNo) {
            $this->update(['status' => 'completed', 'completed_at' => $on, 'handover_type' => $type, 'courier_tracking_no' => $trackingNo, 'completed_by' => $by->name]);
            $this->endWith(($type === 'courier' ? 'Passports sent back by reverse courier'.($trackingNo ? " ({$trackingNo})" : '') : 'Passports handed back at the counter').'. Renewal completed.', $by);
        });
    }

    public function canClose(): bool
    {
        return in_array($this->status, self::CLOSABLE_STAGES, true);
    }

    /** Closed before it goes to JIM: its workers can be in another renewal. */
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
            $missing !== [] => 'Tick off the required documents first: '.implode(', ', $missing).'.',
            trim((string) $this->receipt_no) === '' => 'Key in the '.lcfirst($this->receiptLabel()).' first.',
            default => null,
        };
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
