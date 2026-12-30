<?php

namespace App\Models;

use App\Mail\PassportsReady;
use App\Models\Concerns\AsksAboutRunaways;
use App\Models\Concerns\CanBeMarkedDone;
use App\Models\Concerns\HasPaymentAdvices;
use App\Models\Concerns\HasTags;
use App\Models\Concerns\PaysForWorkers;
use App\Models\Concerns\ProcessedThenApproved;
use App\Notifications\PermitRenewalNotice;
use App\Support\AdvisedWork;
use App\Support\ReceiptFees;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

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
 * (from e-CLAB, only the payment's ref. no.), and can take workers out. Operation then tick Processed, which sends it for
 * approval (ProcessedThenApproved): its workers are Renewal In-Progress from then (IN_PROGRESS_SUBSTATUS), Active or
 * Inactive as they were. Once approved, each worker goes on alone (PermitRenewalWorker::stage): staff submit them
 * to Immigration (FWCMS/JIM), putting on hold one Immigration hold up (HOLD_REASONS) to submit later; ask for the
 * Lanjutan payment, which JIM wait for (PaymentRequest; the user, 29 Dec 2026); record JIM's result for each as it comes
 * back (a renewed permit is saved on the worker's record and makes them Hired); process their green card with CIDB and ask
 * for its payment; and record the CIDB temporary pass. How a worker finishes depends on where the application came from (nextActionFor()): from e-CLAB, staff upload
 * the ePass and the temporary pass to the e-CLAB portal; at the counter, staff tell the contractor the ePass is ready (by
 * email from SKIM with the ePass, emailContractor(), or by phone), then hand the passports back (at the counter or by
 * reverse courier). A worker not
 * renewed, or never submitted, needs no temporary pass: at the counter their passport still goes back. The renewal's
 * stage is its least advanced worker's, those on hold left out (syncStage()), and it is complete once its last worker
 * is. Until a worker goes to JIM, staff can close it.
 */
class PermitRenewal extends Model
{
    use AsksAboutRunaways, CanBeMarkedDone, HasPaymentAdvices, HasTags, PaysForWorkers, ProcessedThenApproved;

    protected $guarded = [];

    /**
     * e-CLAB sends a renewal to the counter once the permit has expired or has fewer than this many days left. SKIM does
     * not enforce it: the dashboard uses it to show who is due at the counter.
     */
    public const COUNTER_WITHIN_DAYS = 10;

    /**
     * A worker's FOMEMA is to be asked for from this many months before their permit ends (dueForFomema()): most PLKS
     * renewals in the legacy system were applied for up to 3 months early.
     */
    public const FOMEMA_WITHIN_MONTHS = 3;

    /** A renewal not with JIM yet this many days after it was received is followed up (FOLLOW_UPS). */
    public const PROCESSING_DAYS = 5;

    /** A renewal with JIM this many days without the PLKS is followed up (FOLLOW_UPS). */
    public const JIM_DAYS = 30;

    /** A worker on hold this many days is followed up (FOLLOW_UPS). */
    public const HOLD_DAYS = 14;

    /**
     * Why Immigration hold a worker up, so they are put on hold while the others go to JIM (the user, 18 Dec 2026), or,
     * with the outsource renewal, details to amend first, such as a wrong date of birth (the user, 19 Dec 2026).
     */
    public const HOLD_REASONS = ['special_pass' => 'Special Pass', 'senarai_syak' => 'Senarai Syak', 'details_to_correct' => 'Details to amend'];

    /** Renewals to follow up, as the legacy renewal dashboard counted them (scopeFollowUp()). */
    public const FOLLOW_UPS = [
        'unprocessed' => 'Not processed yet',
        'processing' => 'Not with JIM after '.self::PROCESSING_DAYS.' days',
        'held' => 'Worker on hold over '.self::HOLD_DAYS.' days',
        'jim' => 'With JIM over '.self::JIM_DAYS.' days, no PLKS yet',
        'unpaid' => 'Payment request not paid',
    ];

    public const STAGES = [
        'draft' => ['label' => 'Draft', 'color' => 'zinc'],
        'in_approval' => ['label' => 'In approval', 'color' => 'amber'],
        'approved' => ['label' => 'Approved', 'color' => 'teal'],
        'submitted' => ['label' => 'Submitted to FWCMS/JIM', 'color' => 'blue'],
        'paid' => ['label' => 'Lanjutan paid', 'color' => 'sky'],
        'jim_received' => ['label' => 'Received from JIM', 'color' => 'indigo'],
        'gc_processed' => ['label' => 'Processed GC/TP', 'color' => 'violet'],
        'tp_received' => ['label' => 'TP CIDB received', 'color' => 'purple'],
        'contractor_told' => ['label' => 'Contractor notified', 'color' => 'fuchsia'],
        'approval_rejected' => ['label' => 'Rejected: to close off', 'color' => 'red'],
        'completed' => ['label' => 'Completed', 'color' => 'green'],
        'rejected' => ['label' => 'Rejected', 'color' => 'red'],
        'closed' => ['label' => 'Closed', 'color' => 'zinc'],
    ];

    /** The module (User::MODULES) its staff open. */
    public const MODULE = 'renewal';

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
    public const ENDED_STAGES = ['completed', 'rejected', 'closed'];

    /** A worker's stages after the approval, in order (PermitRenewalWorker::stage): the renewal's is its least advanced worker's (syncStage()). */
    public const WORKER_STAGES = ['approved', 'submitted', 'paid', 'jim_received', 'gc_processed', 'tp_received', 'contractor_told', 'completed'];

    /** What a worker waits for once Lanjutan is paid (PaysForWorkers). */
    private const AFTER_LANJUTAN = "Waiting for JIM's result.";

    /**
     * The green card steps, the same in an outsource renewal (NEXT_ACTIONS): the money is asked for, unless the employer
     * pays ('other', in the step's own modal); once Finance transferred it, staff pay CIDB in CIMS.
     */
    public const REQUEST_GREEN_CARD = [
        'action' => 'Request green card payment', 'icon' => 'banknote', 'pay' => 'green_card', 'other' => 'Paid by the employer', 'modal' => 'renewal-green-card',
        'text' => 'Ask Finance for the money to pay CIDB with.',
        'info' => ['One request can be for the workers of several applications.', 'Once Finance transfer the money to you, pay CIDB in CIMS and record Processed GC/TP.', 'If the employer pays CIDB, record that instead: nothing is requested.'],
    ];

    public const PROCESS_GREEN_CARD = [
        'action' => 'Process GC/TP', 'icon' => 'id-card-lanyard', 'modal' => 'renewal-green-card',
        'text' => 'The money is transferred: process the green cards and pay CIDB in CIMS, then record the date.',
        'info' => ['For several applications at once, open the payment request: it records them all, with the proforma invoice and the receipt.', 'The next step is the TP. It doesn\'t wait for the invoice or the receipt.'],
    ];

    /**
     * After the approval: what staff record next for the workers at each step (IsPaidForInRenewal::nextStep(); for e-CLAB,
     * see ECLAB_NEXT_ACTIONS), in a modal on the renewal page, on a page of its own (the route named by 'page'), or as a
     * payment request ('pay': its purpose), made in Renewal > Payment Requests, with 'other' for when none is needed. Each
     * is for the workers ticked: the others wait at the step, so no one waits for a worker held up. 'text' is the one line
     * shown; 'info' the points behind it, in an Info tooltip.
     */
    public const NEXT_ACTIONS = [
        'approved' => ['action' => 'Submit to FWCMS/JIM', 'icon' => 'send', 'modal' => 'renewal-jim-submit',
            'text' => 'Submit the application on FWCMS and take the passports to JIM, then record the date.',
            'info' => ['If Immigration hold a worker up (Special Pass, Senarai Syak or details to amend), put them on hold to submit later. The others don\'t wait.']],
        'submitted' => ['action' => 'Request Lanjutan payment', 'icon' => 'banknote', 'pay' => 'lanjutan',
            'text' => 'Ask for the Lanjutan payment, so JIM renew the permits.',
            'info' => ['One request can be for the workers of several renewals, at most RM 50,000: SKIM splits them over as many as it takes.', "Once Finance mark it paid, JIM's result can be recorded."]],
        'paid' => ['action' => 'Record JIM result', 'icon' => 'stamp', 'page' => 'renewals.jim-result',
            'text' => "Record each worker's result as their passport comes back.",
            'info' => ['Their new permit date, or that it was not renewed.', 'A renewed permit is saved on the worker\'s record.']],
        'jim_received' => self::REQUEST_GREEN_CARD,
        'gc_transferred' => self::PROCESS_GREEN_CARD,
        'gc_processed' => ['action' => 'Record CIDB temporary pass', 'icon' => 'inbox', 'modal' => 'renewal-tp',
            'text' => 'Record the date each TP came from CIDB CIMS.',
            'info' => ['The CIDB temporary pass (TP CIDB, Perakuan Pendaftaran Personel Binaan) is the slip CIDB CIMS gives once the green card renewal is paid.']],
        'tp_received' => ['action' => 'Notify contractor', 'icon' => 'mail', 'modal' => 'renewal-tell',
            'text' => 'Notify the contractor that the ePass and the passports are ready.',
            'info' => ['Email them from SKIM, with the ePass (work permit) and the TP CIDB attached, or call them.', 'The passports are collected at the counter or sent back by reverse courier.']],
        'contractor_told' => ['action' => 'Hand over', 'icon' => 'handshake', 'modal' => 'renewal-handover',
            'text' => 'Hand the passports back to the contractor at the counter, or send them by reverse courier.'],
    ];

    /** Where a renewal from e-CLAB differs (nextActionFor()): it goes to JIM without the passports, and ends in the e-CLAB portal. */
    public const ECLAB_NEXT_ACTIONS = [
        'approved' => ['action' => 'Submit to FWCMS/JIM', 'icon' => 'send', 'modal' => 'renewal-jim-submit',
            'text' => 'Submit the application on FWCMS, then record the date.',
            'info' => ['If Immigration hold a worker up (Special Pass, Senarai Syak or details to amend), put them on hold to submit later. The others don\'t wait.']],
        'paid' => ['action' => 'Record JIM result', 'icon' => 'stamp', 'page' => 'renewals.jim-result',
            'text' => "Record each worker's result as it comes in.",
            'info' => ['Their new permit date, or that it was not renewed.', 'A renewed permit is saved on the worker\'s record.']],
        'tp_received' => ['action' => 'Upload to e-CLAB', 'icon' => 'upload', 'modal' => 'renewal-eclab-upload',
            'text' => 'Upload the ePass and the TP to e-CLAB, then record the date.',
            'info' => ['The ePass (work permit) and the CIDB temporary pass go on the application in the e-CLAB portal, where the contractor gets them.']],
    ];

    /**
     * How staff told the contractor the ePass is ready, for a renewal made at the counter: skim, the email SKIM sends
     * (emailContractor(), the user, 28 Dec 2026), recorded as it goes; the others, recorded by staff.
     */
    public const TOLD_VIA = ['skim' => 'Email from SKIM', 'phone' => 'Phone call', 'email' => 'Email sent outside SKIM'];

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
            'processed_at' => 'datetime',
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

    /** The documents uploaded on its Documents tab, newest first. */
    public function documents(): HasMany
    {
        return $this->hasMany(RenewalDocument::class)->latest('uploaded_at')->latest('id');
    }

    /** The emails SKIM sent to its contractor, newest first. */
    public function emails(): HasMany
    {
        return $this->hasMany(PermitRenewalEmail::class)->latest('sent_at')->latest('id');
    }

    /** The tracking log, newest first. */
    public function logs(): HasMany
    {
        return $this->hasMany(PermitRenewalLog::class)->latest('logged_at')->latest('id');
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

    /** Drafts with all they need to be processed (processProblem()), only waiting for someone to tick it. */
    public function scopeReadyToProcess(Builder $query): Builder
    {
        $query->where('permit_renewals.status', 'draft')->whereHas('workers')
            ->whereNotNull('permit_renewals.receipt_no')->where('permit_renewals.receipt_no', '!=', '')
            ->whereHas('contractor', fn (Builder $q) => $q->where(fn (Builder $q) => $q->whereNull('membership_status')->orWhere('membership_status', '!=', 'expired'))
                ->where(fn (Builder $q) => $q->whereNull('membership_expires_at')->orWhereDate('membership_expires_at', '>=', today()->toDateString())));

        return $query->where(function (Builder $q) {
            $q->whereNotNull('permit_renewals.eclab_no')->orWhere(function (Builder $q) {
                foreach (array_keys(self::REQUIRED_DOCUMENTS) as $key) {
                    $q->whereNotNull("permit_renewals.documents_received->{$key}");
                }
            });
        });
    }

    /**
     * A FOLLOW_UPS key: unprocessed, a draft Operation have not processed; processing, received more than
     * PROCESSING_DAYS days ago with a worker not submitted to FWCMS/JIM yet (one on hold is held, not this); held, a
     * worker on hold more than HOLD_DAYS days; jim, a worker submitted more than JIM_DAYS days ago with no result yet;
     * unpaid, a worker on a Lanjutan or green card request not paid yet.
     */
    public function scopeFollowUp(Builder $query, string $kind): Builder
    {
        return match ($kind) {
            'unprocessed' => $query->where('permit_renewals.status', 'draft'),
            'processing' => $query->whereDate('permit_renewals.submitted_at', '<', today()->subDays(self::PROCESSING_DAYS)->toDateString())
                ->where(fn (Builder $q) => $q->whereIn('permit_renewals.status', ['draft', 'in_approval'])
                    ->orWhere(fn (Builder $q) => $q->inProgress()->whereHas('workers', fn (Builder $w) => $w->where('stage', 'approved')->whereNull('hold_reason')))),
            'held' => $query->inProgress()->whereHas('workers', fn (Builder $w) => $w->where('stage', 'approved')->whereNotNull('hold_reason')
                ->whereDate('held_at', '<', today()->subDays(self::HOLD_DAYS)->toDateString())),
            'jim' => $query->inProgress()->whereHas('workers', fn (Builder $w) => $w->whereIn('stage', ['submitted', 'paid'])
                ->whereDate('jim_submitted_at', '<', today()->subDays(self::JIM_DAYS)->toDateString())),
            'unpaid' => $query->inProgress()->whereHas('workers.paymentRequests', fn (Builder $p) => $p->whereIn('payment_requests.status', PaymentRequest::OPEN_STAGES)),
            default => $query,
        };
    }

    /**
     * Renewals at $stage (a STAGES key): before the approval, and once ended, the renewal's own; after it, any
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

    /** @return list<string> a worker's stages after the approval, before they are done */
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

    /** @return Builder<Worker> active Normal workers whose permit has ended or ends by $on, and who are in no renewal being worked on */
    public static function dueWorkers(CarbonInterface $on): Builder
    {
        return Worker::query()
            ->where('workers.status', 'active')->where('workers.type', 'normal')
            ->whereNotNull('workers.permit_expires_at')
            ->whereDate('workers.permit_expires_at', '<=', $on->toDateString())
            ->whereNotIn('workers.id', self::workerIdsInOpenRenewals());
    }

    /** @return Builder<Worker> those due within FOMEMA_WITHIN_MONTHS months with no FOMEMA request for the renewal to come: their contractor is to pay first, in e-CLAB */
    public static function dueForFomema(): Builder
    {
        return self::dueWorkers(today()->addMonthsNoOverflow(self::FOMEMA_WITHIN_MONTHS))
            ->whereNotIn('workers.id', PaymentRequestWorker::currentFomema('fomema')->whereNotNull('worker_id')->select('worker_id'));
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
        // An open Special Pass (SpecialPass::isOpen) is linked, so it isn't missed (the user, 19 Dec 2026)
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

    // ----- After the approval: each worker goes on alone -----

    /** Whether it is past the approval and not finished: its workers are going through JIM. */
    public function isAfterApproval(): bool
    {
        return in_array($this->status, self::openWorkerStages(), true);
    }

    /** What staff record next for the workers at $step (NEXT_ACTIONS, or ECLAB_NEXT_ACTIONS from e-CLAB), or null. */
    public function nextActionFor(string $step): ?array
    {
        return ($this->isFromEclab() ? self::ECLAB_NEXT_ACTIONS[$step] ?? null : null) ?? self::NEXT_ACTIONS[$step] ?? null;
    }

    /**
     * What staff record next: for each step some workers are at, earliest first, its action and those workers; the workers
     * on hold apart (held), as they wait for Immigration, and those whose payment request is not paid yet (waiting).
     *
     * @return list<array{stage: string, action: string, icon: string, text: string, info?: list<string>, modal?: string, page?: string, pay?: string, workers: Collection<int, PermitRenewalWorker>, held: Collection<int, PermitRenewalWorker>, waiting: Collection<int, PermitRenewalWorker>}>
     */
    public function pendingSteps(): array
    {
        return $this->isAfterApproval() ? $this->stepsOf(fn (string $step) => $this->nextActionFor($step)) : [];
    }

    /**
     * To Immigration (FWCMS/JIM): the workers in $submitIds go (with their passports from the counter); every other worker
     * still to submit stays, on hold for the reason in $holds, to submit once Immigration let them. A worker submitted
     * keeps the hold they had, as history. A hold for a Special Pass is only noted: nothing is applied for or approved
     * here (the user, 23 Dec 2026); Special Pass applications are made, and approved, in the contractor's Special Pass tab.
     *
     * @param  list<int|string>  $submitIds  renewal worker IDs
     * @param  array<int, string>  $holds  renewal worker ID => HOLD_REASONS key, for each of the others
     */
    public function submitToJim(User $by, CarbonInterface $on, ?string $note, array $submitIds, array $holds): void
    {
        $this->load('workers');
        $waiting = $this->workers->where('stage', 'approved')->keyBy('id');
        $submitIds = array_map('intval', $submitIds);
        $held = $waiting->except($submitIds);
        abort_unless($waiting->isNotEmpty() && array_diff($submitIds, $waiting->keys()->all()) === []
            && $held->every(fn (PermitRenewalWorker $worker) => isset(self::HOLD_REASONS[$holds[$worker->id] ?? ''])), 400);
        $note = trim((string) $note) ?: null;
        $submitted = $waiting->only($submitIds);

        DB::transaction(function () use ($by, $on, $note, $holds, $submitted, $held) {
            foreach ($submitted as $worker) {
                $worker->update(['stage' => 'submitted', 'jim_submitted_at' => $on, 'jim_submitted_by' => $by->name, 'jim_submission_note' => $note]);
            }
            foreach ($held as $worker) {
                if ($worker->hold_reason !== $holds[$worker->id]) {
                    $worker->update(['hold_reason' => $holds[$worker->id], 'held_at' => $worker->held_at ?? $on, 'held_by' => $by->name]);
                }
            }

            $this->syncStage($by, $on, implode(' ', array_filter([
                $submitted->isNotEmpty() ? 'Submitted to FWCMS/JIM'.$this->forWhom($submitted).'.' : null,
                $held->isNotEmpty() ? 'On hold: '.$held->map(fn (PermitRenewalWorker $w) => "{$w->name} (".self::HOLD_REASONS[$holds[$w->id]].')')->join(', ').'.' : null,
                $note,
            ])));
        });
    }

    /**
     * JIM's result for the workers in $results, their Lanjutan paid, as it comes back (the others stay with JIM): renewed until a new date, or
     * not renewed (with why). A renewed permit is saved on the worker's record, with the new passport if one was given,
     * and the worker is Hired, whatever their substatus was. A worker not renewed, still Renewal In-Progress, gets the
     * substatus and status staff chose, or else the ones they had before the renewal (see leaveWithoutPermit()).
     *
     * @param  array<int, array{renewed: bool, expires_at: ?string, note: ?string, substatus?: ?string, status?: ?string}>  $results  by renewal worker ID
     */
    public function recordJimResult(User $by, CarbonInterface $on, ?string $refNo, array $results): void
    {
        $this->load('workers.labourWorker');
        $withJim = $this->workersAtStep('paid')->keyBy('id');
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
                    $newPassport = $worker->new_passport_no !== null && $worker->new_passport_no !== $labour->passport_no;
                    Worker::replacing("PLKS renewal {$this->workorder_no}", fn () => $labour->update(['permit_expires_at' => $result['expires_at']] + ($newPassport ? [
                        'old_passport_no' => $labour->passport_no,
                        'passport_no' => $worker->new_passport_no,
                        'passport_expires_at' => $worker->new_passport_expires_at ?? $labour->passport_expires_at,
                    ] : [])));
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
     * Ask for the Lanjutan payment ($purpose) of the workers in $amounts, of any PLKS renewals: one request can be for the
     * workers of several (PaymentRequest::ask). For green cards: PaymentRequest::askForGreenCards().
     *
     * @param  array<int|string, float|string|null>  $amounts  renewal worker ID => their amount
     * @return Collection<int, PaymentRequest>
     */
    public static function requestPayment(User $by, string $purpose, array $amounts): Collection
    {
        return PaymentRequest::ask($by, 'plks', $purpose, $amounts, function (array $ids) use ($purpose) {
            PermitRenewalWorker::whereKey($ids)->lockForUpdate()->pluck('id');

            return PermitRenewalWorker::waitingForLanjutan()->whereKey($ids)->with('renewal.workers', 'paymentRequests')->get()
                ->filter(fn (PermitRenewalWorker $worker) => $worker->canBeInPaymentFor($purpose));
        });
    }

    /**
     * The PLKS payment requests its workers are on: Lanjutan and green card ones for them in this renewal, and FOMEMA ones
     * asked for before it, up to a year before it was received (or since, while it is still being worked on), but for
     * the renewal before.
     *
     * @return Builder<PaymentRequest>
     */
    public function paymentRequests(): Builder
    {
        $lines = $this->workers()->reorder()->getQuery();

        return PaymentRequest::query()->where('kind', 'plks')->where(fn (Builder $query) => $query
            ->whereHas('lines', fn (Builder $line) => $line->whereIn('permit_renewal_worker_id', (clone $lines)->select('permit_renewal_workers.id')))
            ->orWhere(fn (Builder $query) => $query->whereIn('purpose', PaymentRequest::FOMEMA_PURPOSES)
                ->where('created_at', '>=', $this->submitted_at->copy()->subYearNoOverflow())
                ->when($this->completed_at ?? $this->closed_at, fn (Builder $query, CarbonInterface $ended) => $query->where('created_at', '<', $ended->copy()->addDay()))
                ->whereHas('lines', fn (Builder $line) => $line->whereIn('payment_request_workers.worker_id', (clone $lines)->whereNotNull('permit_renewal_workers.worker_id')->select('permit_renewal_workers.worker_id'))
                    ->whereNotExists(PaymentRequestWorker::renewedSince($this->submitted_at)))))
            ->latest('id');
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
     * At the counter: the contractor is told the ePass is ready (a TOLD_VIA key; by SKIM's email, $sentTo) and the
     * passports of the workers in $ids are ready to collect.
     *
     * @param  list<int|string>  $ids  renewal worker IDs
     */
    public function tellContractor(User $by, CarbonInterface $on, string $via, array $ids, ?string $sentTo = null): void
    {
        abort_unless(! $this->isFromEclab() && isset(self::TOLD_VIA[$via]), 400);
        $workers = $this->workersAt('tp_received', $ids);

        DB::transaction(function () use ($by, $on, $via, $workers, $sentTo) {
            $workers->each->update(['stage' => 'contractor_told', 'contractor_told_at' => $on, 'contractor_told_by' => $by->name, 'contractor_told_via' => $via]);
            $this->syncStage($by, $on, match ($via) {
                'skim' => "Contractor emailed from SKIM ({$sentTo})",
                'email' => 'ePass emailed to the contractor',
                default => 'Contractor notified by phone that the ePass is ready',
            }.$this->forWhom($workers).'. Passports ready to collect.');
        });
    }

    /**
     * SKIM emails the contractor that the passports of the workers in $ids are ready (App\Mail\PassportsReady), with
     * $files, and keeps it as sent (emails()). They are then told, and the contractor asked about its runaway workers,
     * unless it is an email sent $again. All or nothing: the email goes last, so when the mail server refuses it
     * (TransportExceptionInterface), nothing is recorded; and one at a time, so two staff don't both send it.
     *
     * @param  array{kind: string, to: list<string>, cc: list<string>, subject: string, message: string}  $email
     * @param  list<int>  $ids  renewal worker IDs
     * @param  list<array{name: string, size: int, document_id: ?int}>  $files  as PermitRenewalEmail keeps them
     */
    public function emailContractor(User $by, array $email, array $ids, array $files, bool $again = false): PermitRenewalEmail
    {
        abort_if($this->isFromEclab(), 400);
        $this->ensureNotDone();

        return DB::transaction(function () use ($by, $email, $ids, $files, $again): PermitRenewalEmail {
            static::whereKey($this->id)->lockForUpdate()->first();
            $sentTo = implode(', ', $email['to']);

            if ($again) {
                PermitRenewalLog::event($this, "Contractor emailed again from SKIM ({$sentTo}).", $by->name);
            } else {
                $this->recordRunawayAnswers($by, today(), [], asking: true);
                $this->tellContractor($by, today(), 'skim', $ids, $sentTo);
            }

            $sent = ActivityLog::withoutRecording(fn () => $this->emails()->create([
                'kind' => $email['kind'], 'sent_to' => $sentTo, 'copied_to' => implode(', ', $email['cc']) ?: null,
                'subject' => $email['subject'], 'message' => $email['message'], 'worker_ids' => $ids, 'attachments' => $files,
                'sent_by' => $by->name, 'sent_by_id' => $by->id, 'sent_at' => now(),
            ]));
            ActivityLog::recordAction('emailed', "{$email['subject']}, to {$sentTo}", $this);

            Mail::to($email['to'])->cc($email['cc'])->send(new PassportsReady($sent));

            return $sent;
        });
    }

    /**
     * Its contractor, from the first worker whose ePass is ready (or whose passport goes back): it is then asked about
     * its runaway workers (AsksAboutRunaways).
     *
     * @return list<int>
     */
    public function runawayContractorIds(): array
    {
        $ready = $this->status !== 'closed' && $this->workers->contains(fn (PermitRenewalWorker $worker) => in_array($worker->stage, ['tp_received', 'contractor_told', 'completed'], true));

        return $ready ? [$this->contractor_id] : [];
    }

    protected function runawayCheckColumn(): string
    {
        return 'permit_renewal_id';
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
     * A worker still to submit who won't go to FWCMS/JIM (Immigration keep them held up, say): out of the renewal without a
     * new permit, with why; their status as for a permit not renewed.
     */
    public function leaveOut(PermitRenewalWorker $worker, User $by, string $reason, ?string $substatus = null, ?string $status = null): void
    {
        abort_unless($this->isAfterApproval() && $worker->permit_renewal_id === $this->id && $worker->stage === 'approved', 400);
        $reason = trim($reason);

        DB::transaction(function () use ($worker, $by, $reason, $substatus, $status) {
            $worker->update(['outcome' => 'not_submitted', 'outcome_note' => $reason] + $this->leaveWithoutPermit($by, today()));
            $worker->putBackStatus("Not submitted to FWCMS/JIM in PLKS renewal {$this->workorder_no}.", $by->name, $substatus, $status);
            $this->syncStage($by, today(), "{$worker->name} ({$worker->passport_no}) will not be submitted to FWCMS/JIM: {$reason}");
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
     * The workers in $ids, every one at $step (else a 400).
     *
     * @param  list<int|string>  $ids  renewal worker IDs
     * @return Collection<int, PermitRenewalWorker>
     */
    private function workersAt(string $step, array $ids): Collection
    {
        $this->load('workers.paymentRequests');
        $workers = $this->workersAtStep($step)->whereIn('id', array_map('intval', $ids))->values();
        abort_unless($ids !== [] && $workers->count() === count(array_unique($ids)), 400);

        return $workers;
    }

    /** " for Aung Min and Kyaw Zin", or " for 5 workers": nothing when it is every worker in the renewal. */
    public function forWhom(Collection $workers): string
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

    /** Before any worker goes to JIM (in approval, it is returned or taken back first). */
    public function canClose(): bool
    {
        return $this->isDraft() || ($this->status === 'approved' && $this->workers->every(fn (PermitRenewalWorker $w) => $w->stage === 'approved' && ! $w->outcome));
    }

    /**
     * Closed before it goes to JIM: its workers can be in another renewal. Those still Renewal In-Progress stay so,
     * unless $putStatusBack: then each has the status from before the renewal again.
     *
     * @return int how many workers' status was put back
     */
    public function close(User $by, string $reason, CarbonInterface $on, bool $putStatusBack = false): int
    {
        abort_unless($this->canClose(), 400);
        $reason = trim($reason);

        return DB::transaction(function () use ($by, $reason, $on, $putStatusBack): int {
            $putBack = $putStatusBack ? $this->putStatusesBack("{$this->approvalName()} closed: {$reason}", $by) : 0;
            $this->update(['status' => 'closed', 'closed_at' => $on, 'close_reason' => $reason]);
            $this->endWith("Application closed: {$reason}", $by);

            return $putBack;
        });
    }

    /** The step that ends the renewal: kept on the tracking log, and the renewal is ticked as done (CanBeMarkedDone). */
    private function endWith(string $event, User $by): void
    {
        PermitRenewalLog::event($this, $event, $by->name);
        $this->closeOff($by, $event);
    }

    // ----- Processed, then approved (ProcessedThenApproved) -----

    /** Why the draft can't be processed, so sent for approval, or null. */
    public function processProblem(): ?string
    {
        $missing = $this->missingDocuments();

        return match (true) {
            (bool) self::contractorProblem($this->contractor) => self::contractorProblem($this->contractor),
            $this->workers()->doesntExist() => 'The application has no workers.',
            $missing !== [] => $this->documentsProblem(),
            trim((string) $this->receipt_no) === '' => 'Key in the '.lcfirst($this->receiptLabel()).' first.',
            default => null,
        };
    }

    /**
     * The part of the draft processProblem() is about, put right on its tab of the renewal's page: 'workers', or
     * 'documents' (the documents or the receipt no.); null with no problem, or the contractor's, put right outside it.
     */
    public function processProblemPart(): ?string
    {
        return match (true) {
            ! $this->isDraft() || (bool) self::contractorProblem($this->contractor) => null,
            $this->workers()->doesntExist() => 'workers',
            $this->processProblem() !== null => 'documents',
            default => null,
        };
    }

    /** The required documents still to tick off, as processProblem() gives them, or null. */
    public function documentsProblem(): ?string
    {
        $missing = $this->missingDocuments();

        return $missing ? 'Tick off the required documents first: '.implode(', ', $missing).'.' : null;
    }

    public function approvalName(): string
    {
        return "PLKS renewal {$this->workorder_no}";
    }

    // ----- Its payment advice (HasPaymentAdvices) -----

    public function advisedWork(): AdvisedWork
    {
        return AdvisedWork::ofRenewal($this);
    }

    public function advisedContractor(): Contractor
    {
        return $this->contractor;
    }

    public function advisedAs(): string
    {
        return 'renewal';
    }

    /**
     * The fees its receipt covers (FEES).
     *
     * @return array<string, mixed>
     */
    protected function keptOfReceipt(?Receipt $receipt): array
    {
        return ['fees' => $receipt ? self::feesCoveredBy($receipt) : null];
    }

    /**
     * Which of FEES a receipt covers, from the fees on it, or null for none. CLAB's are those with its own service tax:
     * the admin fee, the green card and what it charges for processing.
     *
     * @return ?list<string>
     */
    public static function feesCoveredBy(Receipt $receipt): ?array
    {
        $fees = $receipt->lines()->pluck('fee');

        return array_keys(array_filter([
            'immigration' => $fees->contains(fn (string $fee): bool => (ReceiptFees::find($fee)['payee'] ?? null) === 'jim'),
            'clab' => $fees->contains(fn (string $fee): bool => (ReceiptFees::find($fee)['sst'] ?? false) && ReceiptFees::sstIsClabs($fee)),
            'insurance_guarantee' => $fees->contains('insurance_ig'),
            'hospitalisation' => $fees->contains('insurance_fwhs'),
        ])) ?: null;
    }

    /** Completed, rejected in approval and closed off, or closed: it is ticked as done. */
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

    protected function workersToRenew(): HasMany
    {
        return $this->workers();
    }

    protected function approvedNext(): string
    {
        return 'Next: submit it to FWCMS/JIM.';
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
