<?php

namespace App\Models;

use App\Support\OptionLists;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class Worker extends Model
{
    protected $guarded = [];

    /** Placeholder statuses until CLAB confirms its list. */
    public const STATUSES = [
        'active' => ['label' => 'Active', 'color' => 'green'],
        'inactive' => ['label' => 'Inactive', 'color' => 'zinc'],
    ];

    /**
     * Active or inactive: what Configuration > Labour > Substatuses says $substatus counts as (CLAB confirmed the
     * grouping, 6 Dec 2026). One the list doesn't have counts as active.
     */
    public static function statusForSubstatus(string $substatus): string
    {
        return OptionLists::groups('substatuses')[$substatus] ?? 'active';
    }

    /**
     * Why the worker can't move to $substatus, or null when it can. Which substatuses staff may choose is
     * Configuration's (OptionLists::values('substatuses')), checked by Labour > Change Status.
     */
    public function substatusChangeProblem(string $substatus): ?string
    {
        return $substatus === $this->substatus ? "Already {$substatus}." : null;
    }

    /**
     * Record the change in the worker's status history and apply it. The status follows the substatus, unless $status
     * is given (in a renewal, a worker is Renewal In-Progress as Active or Inactive as they were). A worker who stops
     * working leaves any outsource contract they were on, unless $keepContract (away on leave: they're coming back).
     */
    public function changeSubstatus(string $substatus, string $reason, string $by, bool $keepContract = false, ?string $status = null): void
    {
        $status ??= self::statusForSubstatus($substatus);

        $this->statusChanges()->create([
            'from_status' => $this->status,
            'from_substatus' => $this->substatus,
            'to_status' => $status,
            'to_substatus' => $substatus,
            'reason' => trim($reason),
            'changed_by' => $by,
            'changed_at' => now(),
        ]);

        $this->update(['status' => $status, 'substatus' => $substatus]);

        if ($status === 'inactive' && ! $keepContract) {
            WorkerContract::endFor($this, today(), "No longer working: {$substatus}.");
        }
    }

    public function statusChanges(): HasMany
    {
        return $this->hasMany(WorkerStatusChange::class)->latest('changed_at');
    }

    /** Whether the worker, Runaway, is still with their contractor: each time asked, newest first. */
    public function runawayChecks(): HasMany
    {
        return $this->hasMany(RunawayCheck::class)->latest('id');
    }

    public function latestRunawayCheck(): HasOne
    {
        return $this->hasOne(RunawayCheck::class)->latestOfMany();
    }

    public function leaveApplications(): HasMany
    {
        return $this->hasMany(LeaveApplication::class)->latest('leave_from');
    }

    /** The leave the worker is away on: approved, started and not recorded as back, even past its return date. */
    public function currentLeave(): ?LeaveApplication
    {
        return $this->leaveApplications->first(fn (LeaveApplication $leave) => in_array($leave->status(), ['on_leave', 'overdue'], true));
    }

    /**
     * Normal: the contractor pays the worker's salary directly.
     * Outsource: the worker is on CLAB's contract with the contractor (WorkerContract, usually a year), and the contractor
     * pays the salary through CLAB's e-Salary system: it reports hours, overtime and deductions each month, pays CLAB,
     * and CLAB pays the worker. A Normal worker's permit is renewed online by the contractor, or at CLAB's counter once
     * it has expired or has fewer than 10 days left (PermitRenewal); an Outsource worker's is renewed another way. Passports
     * are the contractor's to renew; CLAB only reminds.
     */
    public const TYPES = [
        'normal' => 'Normal',
        'outsource' => 'Outsource',
    ];

    public const GENDERS = ['male' => 'Male', 'female' => 'Female'];

    /**
     * A work permit (PLKS) lasts a year. A renewal runs from the last permit's expiry, so one renewed early can end up
     * to about 15 months from today (legacy: 99.9% of renewals since 2024 add one year exactly, most applied for up to
     * 3 months early); a permit that has lapsed, or a first one, runs from when it is issued.
     */
    public static function latestPermitExpiry(?CarbonInterface $lastPermit, ?CarbonInterface $issuedOn = null): CarbonInterface
    {
        $from = $issuedOn ?? today();

        return ($lastPermit?->gt($from) ? $lastPermit : $from)->copy()->addYearNoOverflow();
    }

    /** The most years a foreign worker may work in Malaysia, counted from the entry date (Normal and Outsource alike). */
    public const MAX_YEARS_IN_MALAYSIA = 13;

    /** Months before the 13-year limit when SKIM starts warning. */
    public const WORK_LIMIT_WARNING_MONTHS = 12;

    /**
     * Months after a work permit expired when CLAB lodges a police report for a worker still on record as active:
     * by then they are likely to have run away. The report sets them to POLICE_REPORT_SUBSTATUS (Inactive).
     */
    public const POLICE_REPORT_AFTER_MONTHS = 2;

    public const POLICE_REPORT_SUBSTATUS = self::RUNAWAY_SUBSTATUS;

    /**
     * A worker who ran away: set by a police report, and asked about when their contractor is told their renewed workers'
     * ePass is ready (RunawayCheck).
     */
    public const RUNAWAY_SUBSTATUS = 'Runaway';

    /** Set once CLAB has cancelled at JIM the permit of a runaway worker no longer with their contractor. */
    public const CANCEL_PERMIT_SUBSTATUS = 'Cancel Permit';

    /** The 13-year limit for the labour list's filter. */
    public const WORK_LIMIT = [
        'over' => ['label' => 'Reached', 'color' => 'red'],
        'soon' => ['label' => 'Within 12 months', 'color' => 'amber'],
    ];

    /** How soon the passport expires, soonest first (the Labour dashboard and the labour list's filter). */
    public const PASSPORT_EXPIRY = [
        'expired' => ['label' => 'Expired', 'color' => 'red'],
        '60d' => ['label' => 'Within 60 days', 'color' => 'amber'],
        '6m' => ['label' => '61 days to 6 months', 'color' => 'blue'],
        'later' => ['label' => 'More than 6 months', 'color' => 'green'],
    ];

    /**
     * Work permit (PLKS) no.: "EP" then 18 letters or digits, e.g. EP900516228180525F09.
     * Confirmed by CLAB (7 Dec 2026): always "EP" followed by 18 characters.
     */
    public const PERMIT_NO_PATTERN = '/^EP[A-Z0-9]{18}$/i';

    /** States of Peninsular Malaysia, where CLAB places workers. */
    public const STATES = [
        'Johor', 'Kedah', 'Kelantan', 'Kuala Lumpur', 'Melaka', 'Negeri Sembilan', 'Pahang', 'Perak',
        'Perlis', 'Pulau Pinang', 'Putrajaya', 'Selangor', 'Terengganu',
    ];

    /** How the passport or permit being replaced now was replaced, kept with the past one: see replacing(). */
    private static ?string $replacedHow = null;

    /** Whether the change being saved puts a mistake right rather than replacing anything: see correcting(). */
    private static bool $correcting = false;

    /**
     * An outsource worker belongs to the arrival batch of their entry date (ArrivalBatch); others to none.
     * A passport or permit replaced is kept (pastPassports, pastPermits), however it changed: a new passport no., or a
     * permit's no. or expiry (a renewal, or a new one added in Edit Worker). Filling in what was blank replaces nothing,
     * nor does a mistake put right (correcting()).
     */
    protected static function booted(): void
    {
        static::saving(function (Worker $worker): void {
            if ($worker->isDirty(['type', 'entered_at']) || ($worker->type === 'outsource' && $worker->entered_at && ! $worker->arrival_batch_no)) {
                $worker->arrival_batch_no = $worker->type === 'outsource' && $worker->entered_at ? ArrivalBatch::numberFor($worker->entered_at) : null;
            }
        });

        static::updated(function (Worker $worker): void {
            $replaced = fn (string $field) => $worker->wasChanged($field) && $worker->getOriginal($field) !== null;
            $how = ['replaced_on' => today(), 'replaced_by' => auth()->user()?->name ?? ActivityLog::SKIM, 'note' => self::$replacedHow];

            if (! self::$correcting && $replaced('passport_no')) {
                $worker->pastPassports()->create([
                    'passport_no' => $worker->getOriginal('passport_no'),
                    'issue_place' => $worker->getOriginal('passport_issue_place'),
                    'expires_at' => $worker->getOriginal('passport_expires_at'),
                ] + $how);
            }
            if (! self::$correcting && ($replaced('permit_no') || $replaced('permit_expires_at'))) {
                $worker->pastPermits()->create(['permit_no' => $worker->getOriginal('permit_no'), 'expires_at' => $worker->getOriginal('permit_expires_at')] + $how);
            }
            if ($worker->wasChanged(['passport_no', 'passport_expires_at'])) {
                $worker->carryPassportToOpenRenewals($worker->getOriginal('passport_no'), self::$correcting);
            }
        });
    }

    /**
     * The passport changed here while the worker is in an open PLKS or outsource renewal, before its permit result: it
     * becomes that renewal's new passport (saved back here with the renewed permit), unless staff keyed in another one
     * there. Back to the passport the renewal began with, the renewal has no new passport again. A mistake put right in
     * the passport no. the renewal began with corrects the renewal's copy of it instead. Each change is noted in the
     * renewal's tracking log.
     *
     * @param  ?string  $before  the passport no. before this change: a renewal's new passport that was this one follows
     * @param  bool  $corrected  the passport no. was put right (correcting()), not replaced
     */
    private function carryPassportToOpenRenewals(?string $before, bool $corrected): void
    {
        $openBeforeResult = fn (Builder $lines, array $stages) => $lines->where('worker_id', $this->id)->whereNull('outcome')
            ->where(fn (Builder $stage) => $stage->whereNull('stage')->orWhereIn('stage', $stages))
            ->whereHas('renewal', fn (Builder $renewal) => $renewal->inProgress())->with('renewal')->get();
        $lines = [
            ...$openBeforeResult(PermitRenewalWorker::query(), ['approved', 'submitted']),
            ...$openBeforeResult(OutsourceRenewalWorker::query(), ['approved', 'submitted', 'paid']),
        ];
        $by = auth()->user()?->name ?? ActivityLog::SKIM;

        foreach ($lines as $line) {
            $log = fn (string $remarks) => $line->renewal instanceof PermitRenewal
                ? PermitRenewalLog::event($line->renewal, $remarks, $by)
                : OutsourceRenewalLog::event($line->renewal, $remarks, $by);

            if ($corrected && $before !== $this->passport_no && $line->passport_no === $before) {
                $line->update(['passport_no' => $this->passport_no]);
                $log("Passport no. of {$line->name} corrected from {$before} to {$this->passport_no} in Labour.");

                continue;
            }
            if ($line->new_passport_no !== null && $line->new_passport_no !== $before) {
                continue;
            }
            $new = $this->passport_no !== $line->passport_no ? $this->passport_no : null;
            $expiry = $new ? $this->passport_expires_at : null;
            if ($line->new_passport_no === $new && $line->new_passport_expires_at?->toDateString() === $expiry?->toDateString()) {
                continue;
            }

            $line->update(['new_passport_no' => $new, 'new_passport_expires_at' => $expiry]);
            $log($new
                ? "New passport {$new}".($expiry ? ' (expires '.$expiry->format('d M Y').')' : '')." for {$line->name}, from their record in Labour."
                : "{$line->name}'s passport is {$line->passport_no} again in Labour: no new passport.");
        }
    }

    /**
     * Runs $change with $how ("PLKS renewal 100379/12/26", "Edit Worker"…) kept on any passport or permit it replaces.
     *
     * @template T
     *
     * @param  Closure(): T  $change
     * @return T
     */
    public static function replacing(string $how, Closure $change): mixed
    {
        $before = self::$replacedHow;
        self::$replacedHow = $how;

        try {
            return $change();
        } finally {
            self::$replacedHow = $before;
        }
    }

    /**
     * Runs $change as a mistake put right (Edit Worker, typed over): a passport or permit it changes is corrected in
     * place, so no past one is kept, and an open renewal's copy of the passport no. is corrected too.
     *
     * @template T
     *
     * @param  Closure(): T  $change
     * @return T
     */
    public static function correcting(Closure $change): mixed
    {
        $before = self::$correcting;
        self::$correcting = true;

        try {
            return $change();
        } finally {
            self::$correcting = $before;
        }
    }

    protected function casts(): array
    {
        return [
            'permit_expires_at' => 'date',
            'passport_expires_at' => 'date',
            'entered_at' => 'date',
            'date_of_birth' => 'date',
            'green_card_expires_at' => 'date',
            'contract_expires_at' => 'date',
            'cv_expires_at' => 'date',
            'cv_fee_paid_at' => 'date',
            'salary' => 'decimal:2',
            'jtk_submitted' => 'boolean',
        ];
    }

    public function genderLabel(): ?string
    {
        return self::GENDERS[$this->gender] ?? null;
    }

    public function age(): ?int
    {
        return $this->date_of_birth ? (int) $this->date_of_birth->diffInYears(today()) : null;
    }

    /**
     * The worker's work trades, in code order: a set, with no main one. Each has its own skill certificate (SKK) once
     * accredited.
     */
    public function trades(): HasMany
    {
        return $this->hasMany(WorkerTrade::class)->orderBy('code');
    }

    /** @return list<string> the worker's trade codes, in code order */
    public function tradeCodes(): array
    {
        return array_column($this->savedTrades(), 'code');
    }

    /** @return list<string> the worker's trades as "GW – General Worker" (tradeLabels) */
    public function workTradeLabels(): array
    {
        return self::tradeLabels($this->tradeCodes());
    }

    /**
     * Trades as "GW – General Worker": each code with its name from Configuration > Labour > Work Trades, or the code
     * alone if the list doesn't have it.
     *
     * @param  list<string>  $codes
     * @return list<string>
     */
    public static function tradeLabels(array $codes): array
    {
        $names = $codes ? OptionLists::names('work-trades') : [];

        return array_map(fn (string $code) => isset($names[$code]) ? "{$code} – {$names[$code]}" : $code, $codes);
    }

    /**
     * The worker's trades as setTrades takes them.
     *
     * @return list<array{code: string, accredited_at: ?string, certificate_no: ?string}>
     */
    public function savedTrades(): array
    {
        return self::tradeRows($this->trades->map(fn (WorkerTrade $trade) => [
            'code' => $trade->code, 'accredited_at' => $trade->accredited_at?->toDateString(), 'certificate_no' => $trade->certificate_no,
        ])->all());
    }

    /**
     * Gives the worker exactly these trades, each with its skill certificate if accredited, logged on the worker as a
     * change to its "Work trades". A trade is its code, or a row with the code, date accredited and certificate no.
     *
     * @param  list<string|array{code: string, accredited_at?: ?string, certificate_no?: ?string}>  $trades
     */
    public function setTrades(array $trades): void
    {
        $trades = self::tradeRows($trades);
        $before = $this->savedTrades();

        if ($trades === $before) {
            return;
        }

        DB::transaction(function () use ($trades): void {
            $this->trades()->whereNotIn('code', array_column($trades, 'code'))->delete();
            foreach ($trades as $trade) {
                $this->trades()->updateOrCreate(['code' => $trade['code']], Arr::except($trade, 'code'));
            }
        });
        $this->unsetRelation('trades');

        ActivityLog::recordFieldChange($this, 'work_trades', self::tradesSummary($before), self::tradesSummary($trades));
    }

    /**
     * Trades as kept: codes and certificate nos. trimmed and in capitals, dates as 2026-06-01, blanks as null, each
     * trade once (the first given), in code order.
     *
     * @param  array<mixed>  $trades
     * @return list<array{code: string, accredited_at: ?string, certificate_no: ?string}>
     */
    public static function tradeRows(array $trades): array
    {
        $text = fn (mixed $value): ?string => is_string($value) && trim($value) !== '' ? strtoupper(trim($value)) : null;

        return collect($trades)
            ->map(fn (mixed $trade) => is_array($trade) ? $trade : ['code' => $trade])
            ->map(fn (array $trade) => [
                'code' => $text($trade['code'] ?? null),
                'accredited_at' => filled($trade['accredited_at'] ?? null) ? Carbon::parse($trade['accredited_at'])->toDateString() : null,
                'certificate_no' => $text($trade['certificate_no'] ?? null),
            ])
            ->filter(fn (array $trade) => $trade['code'] !== null)
            ->unique('code')->sortBy('code', SORT_STRING)->values()->all();
    }

    /**
     * Trades as one line, for the activity log: "GW (SKK/GW/2026/00012, 01 Jun 2026), TL".
     *
     * @param  list<array{code: string, accredited_at: ?string, certificate_no: ?string}>  $trades
     */
    public static function tradesSummary(array $trades): ?string
    {
        return collect($trades)->map(function (array $trade) {
            $certificate = array_filter([$trade['certificate_no'], $trade['accredited_at'] ? Carbon::parse($trade['accredited_at'])->format('d M Y') : null]);

            return $trade['code'].($certificate ? ' ('.implode(', ', $certificate).')' : '');
        })->join(', ') ?: null;
    }

    /** The worker's bank accounts, by bank: no main one. */
    /** The passports the worker had before, the latest replaced first. */
    public function pastPassports(): HasMany
    {
        return $this->hasMany(WorkerPastPassport::class)->orderByDesc('replaced_on')->orderByDesc('id');
    }

    /** The work permits (PLKS) the worker had before, the latest replaced first. */
    public function pastPermits(): HasMany
    {
        return $this->hasMany(WorkerPastPermit::class)->orderByDesc('replaced_on')->orderByDesc('id');
    }

    public function bankAccounts(): HasMany
    {
        return $this->hasMany(WorkerBankAccount::class)->orderBy('bank_name')->orderBy('account_no');
    }

    /**
     * The worker's bank accounts as setBankAccounts takes them.
     *
     * @return list<array{bank_name: ?string, account_no: ?string}>
     */
    public function savedBankAccounts(): array
    {
        return self::bankAccountRows($this->bankAccounts->map(fn (WorkerBankAccount $account) => $account->only('bank_name', 'account_no'))->all());
    }

    /**
     * Gives the worker exactly these bank accounts (bank and account no.), logged on the worker as a change to its
     * "Bank accounts".
     *
     * @param  list<array{bank_name?: ?string, account_no?: ?string}>  $accounts
     */
    public function setBankAccounts(array $accounts): void
    {
        $accounts = self::bankAccountRows($accounts);
        $before = $this->savedBankAccounts();

        if ($accounts === $before) {
            return;
        }

        DB::transaction(function () use ($accounts): void {
            $kept = array_map(fn (array $account) => $this->bankAccounts()->firstOrCreate($account)->id, $accounts);
            $this->bankAccounts()->whereNotIn('id', $kept)->delete();
        });
        $this->unsetRelation('bankAccounts');

        ActivityLog::recordFieldChange($this, 'bank_accounts', self::bankAccountsSummary($before), self::bankAccountsSummary($accounts));
    }

    /**
     * Bank accounts as kept: trimmed, blanks as null, an account with neither left out, each account once, by bank.
     *
     * @param  array<mixed>  $accounts
     * @return list<array{bank_name: ?string, account_no: ?string}>
     */
    public static function bankAccountRows(array $accounts): array
    {
        $text = fn (mixed $value): ?string => is_string($value) && trim($value) !== '' ? trim($value) : null;

        return collect($accounts)
            ->filter(fn (mixed $account) => is_array($account))
            ->map(fn (array $account) => ['bank_name' => $text($account['bank_name'] ?? null), 'account_no' => $text($account['account_no'] ?? null)])
            ->reject(fn (array $account) => $account['bank_name'] === null && $account['account_no'] === null)
            ->unique(fn (array $account) => mb_strtolower($account['bank_name'].'|'.$account['account_no']))
            ->sortBy(fn (array $account) => mb_strtolower($account['bank_name'].'|'.$account['account_no']))
            ->values()->all();
    }

    /**
     * Bank accounts as one line, for the activity log: "Maybank 114012345678, CIMB Bank 7001234567".
     *
     * @param  list<array{bank_name: ?string, account_no: ?string}>  $accounts
     */
    public static function bankAccountsSummary(array $accounts): ?string
    {
        return collect($accounts)->map(fn (array $account) => trim($account['bank_name'].' '.$account['account_no']))->join(', ') ?: null;
    }

    /**
     * The skill certificate (SKK) for the compliance check: in place once one trade is accredited.
     *
     * @return array{0: bool, 1: string}
     */
    private function skillCertificate(): array
    {
        $trades = $this->trades;
        $accredited = $trades->filter(fn (WorkerTrade $trade) => $trade->isAccredited())->count();

        return match (true) {
            $accredited === 0 => [false, 'Not accredited'],
            $accredited === $trades->count() => [true, 'Accredited'],
            default => [true, "{$accredited} of {$trades->count()} trades accredited"],
        };
    }

    /** Address in Malaysia, one line per part. */
    public function addressLines(): array
    {
        return array_values(array_filter([
            $this->address_line1, $this->address_line2, $this->address_line3,
            trim($this->postcode.' '.$this->state) ?: null,
        ]));
    }

    /** The latest photo with a file behind it: the worker's current photo (older ones stay on file). */
    public function photo(): HasOne
    {
        return $this->hasOne(WorkerDocument::class)->ofMany(['sequence' => 'max'], fn ($q) => $q->where('type', 'photo')->whereNotNull('path'));
    }

    /** Served through the app (staff only), not from public storage: it is personal data. */
    public function photoUrl(): ?string
    {
        return $this->photo ? route('labour.workers.photo', ['worker' => $this, 'v' => $this->photo->id]) : null;
    }

    public function initials(): string
    {
        return str($this->name)->replace('Md. ', '')->explode(' ')->filter()->take(2)->map(fn ($w) => mb_substr($w, 0, 1))->implode('');
    }

    /**
     * Labour compliance, as on the legacy worker form (A = available, N/A = not available).
     * Each check: label, whether it is in place, and a short note.
     */
    public function compliance(): array
    {
        $greenCard = match (true) {
            ! $this->green_card_expires_at => [false, 'Not registered'],
            $this->green_card_expires_at->isPast() => [false, 'Expired '.$this->green_card_expires_at->format('d M Y')],
            default => [true, 'Valid until '.$this->green_card_expires_at->format('d M Y')],
        };

        $skk = $this->skillCertificate();
        $accounts = $this->bankAccounts->filter(fn (WorkerBankAccount $account) => filled($account->account_no));

        return [
            'green_card' => ['label' => 'CIDB Green Card', 'ok' => $greenCard[0], 'note' => $greenCard[1]],
            'skk' => ['label' => 'Skill certificate (SKK)', 'ok' => $skk[0], 'note' => $skk[1]],
            'bank' => ['label' => 'Bank account', 'ok' => $accounts->isNotEmpty(), 'note' => $accounts->isEmpty() ? 'Not registered' : ($accounts->pluck('bank_name')->filter()->unique()->join(', ') ?: 'Registered')],
            'socso' => ['label' => 'SOCSO', 'ok' => (bool) $this->socso_no, 'note' => $this->socso_no ? 'Registered' : 'Not registered'],
            'epf' => ['label' => 'EPF', 'ok' => (bool) $this->kwsp_no, 'note' => $this->kwsp_no ? 'Registered' : 'Not registered'],
        ];
    }

    /** Employers, newest first: the current one (no end date), then past ones. */
    public function employments(): HasMany
    {
        return $this->hasMany(WorkerEmployment::class)->orderByRaw('ended_at is null desc')->latest('started_at');
    }

    public function currentEmployment(): HasOne
    {
        return $this->hasOne(WorkerEmployment::class)->whereNull('ended_at');
    }

    /** CLAB's outsource contracts the worker has been on, newest first (WorkerContract). */
    public function contracts(): HasMany
    {
        return $this->hasMany(WorkerContract::class)->latest('starts_at')->latest('id');
    }

    /** The VDR batch place that brought the worker in, if they came through VDR. */
    public function vdrBatchWorker(): HasOne
    {
        return $this->hasOne(VdrBatchWorker::class, 'worker_id');
    }

    /**
     * The outsource contract the worker is on with their current contractor, if any: an outsource local transfer,
     * or the outsource VDR batch that brought them in. They go back to CLAB when it ends.
     */
    public function outsourcePlacement(): LocalTransfer|VdrBatch|null
    {
        $current = $this->employments->first(fn (WorkerEmployment $employment) => $employment->isCurrent());

        if (! $current) {
            return null;
        }

        if ($current->local_transfer_id) {
            $transfer = $current->localTransfer;

            return $transfer->needsContract() && $transfer->status === 'completed' ? $transfer : null;
        }

        $batch = $this->vdrBatchWorker?->batch;

        return $batch?->hasContract() && $batch->handed_over_at && $batch->workorder->contractor_id === $current->contractor_id ? $batch : null;
    }

    public function documents(): HasMany
    {
        return $this->hasMany(WorkerDocument::class)->latest('uploaded_at');
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status]['label'] ?? ucfirst($this->status);
    }

    public function statusColor(): string
    {
        return self::STATUSES[$this->status]['color'] ?? 'zinc';
    }

    public function substatusLabel(): string
    {
        return $this->substatus ?: 'Unknown';
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->type] ?? ucfirst($this->type);
    }

    /** Whole years since the worker entered Malaysia, e.g. "3 years" or "Under 1 year". */
    public function yearsInMalaysia(): ?string
    {
        if (! $this->entered_at) {
            return null;
        }

        $years = (int) $this->entered_at->diffInYears(today());

        return $years < 1 ? 'Under 1 year' : $years.' '.str('year')->plural($years);
    }

    /** The last day the worker may work in Malaysia: 13 years from the entry date, less a day. */
    public function workLimitDate(): ?Carbon
    {
        return $this->entered_at?->copy()->addYearsNoOverflow(self::MAX_YEARS_IN_MALAYSIA)->subDay();
    }

    /** "over" once the 13-year limit has passed, "soon" within 12 months of it, otherwise null. */
    public function workLimitTone(): ?string
    {
        $limit = $this->workLimitDate();

        return match (true) {
            ! $limit => null,
            $limit->lt(today()) => 'over',
            $limit->lte(today()->addMonthsNoOverflow(self::WORK_LIMIT_WARNING_MONTHS)) => 'soon',
            default => null,
        };
    }

    /** Why the worker can't work until $until (a contract's last day, or today), or null: the 13-year limit falls before it. */
    public function workLimitProblem(?Carbon $until = null): ?string
    {
        $limit = $this->workLimitDate();

        return match (true) {
            ! $limit => null,
            $limit->lt(today()) => 'Past the 13-year limit ('.$limit->format('d M Y').')',
            $until && $limit->lt($until) => '13-year limit on '.$limit->format('d M Y').', before the contract ends',
            default => null,
        };
    }

    public function contractor(): BelongsTo
    {
        return $this->belongsTo(Contractor::class)->withoutGlobalScope(Contractor::NOT_CLAB);
    }

    public function recruiter(): BelongsTo
    {
        return $this->belongsTo(Recruiter::class);
    }

    public function specialPasses(): HasMany
    {
        return $this->hasMany(SpecialPass::class);
    }

    /** Local transfers the worker has been put in, whatever came of them. */
    public function localTransfers(): BelongsToMany
    {
        return $this->belongsToMany(LocalTransfer::class)->using(LocalTransferWorker::class);
    }

    /**
     * Work permit (PLKS) or passport expiring within 60 days, today and the 60th day included.
     * Shared by the labour list filter, the daily alert and the badge on the Home box.
     */
    public function scopeExpiringSoon(Builder $query): Builder
    {
        $window = [today(), today()->addDays(60)];

        return $query->where(fn (Builder $q) => $q
            ->whereBetween('workers.permit_expires_at', $window)
            ->orWhereBetween('workers.passport_expires_at', $window));
    }

    /** Records added to SKIM in the calendar month that $day falls in (the Labour dashboard and the "Added this month" filter). */
    public function scopeAddedInMonth(Builder $query, CarbonInterface $day): Builder
    {
        $start = $day->copy()->startOfMonth();

        return $query->where('workers.created_at', '>=', $start)->where('workers.created_at', '<', $start->copy()->addMonth());
    }

    /** Workers past the 13-year limit ("over"), or reaching it within 12 months ("soon"): see workLimitTone(). */
    public function scopeWorkLimit(Builder $query, string $tone): Builder
    {
        $entered = 'workers.entered_at';
        // The limit is passed once 13 years since entry have gone by.
        $overOnOrBefore = today()->subYearsNoOverflow(self::MAX_YEARS_IN_MALAYSIA);
        $soonOnOrBefore = today()->addMonthsNoOverflow(self::WORK_LIMIT_WARNING_MONTHS)->addDay()->subYearsNoOverflow(self::MAX_YEARS_IN_MALAYSIA);

        return match ($tone) {
            'over' => $query->whereDate($entered, '<=', $overOnOrBefore),
            'soon' => $query->whereDate($entered, '>', $overOnOrBefore)->whereDate($entered, '<=', $soonOnOrBefore),
            default => $query,
        };
    }

    /** Still active, with the work permit expired at least two months ago: CLAB lodges a police report for them. */
    /**
     * Runaway workers whose contractor said they are no longer with them (RunawayCheck): CLAB cancels the permit at JIM
     * once the contractor's police report and Cancel Permit fee are in, and staff set them to Cancel Permit.
     */
    public function scopeCancelPermitDue(Builder $query): Builder
    {
        return $query->where('workers.substatus', self::RUNAWAY_SUBSTATUS)
            ->whereHas('latestRunawayCheck', fn (Builder $check) => $check->where('answer', 'left_contractor'));
    }

    public function scopePoliceReportDue(Builder $query): Builder
    {
        return $query->where('workers.status', 'active')
            ->whereDate('workers.permit_expires_at', '<=', today()->subMonthsNoOverflow(self::POLICE_REPORT_AFTER_MONTHS));
    }

    /** Passport expiring in one of the PASSPORT_EXPIRY bands; "60d" is the same window as scopeExpiringSoon(). */
    public function scopePassportExpiry(Builder $query, string $band): Builder
    {
        $expires = 'workers.passport_expires_at';

        return match ($band) {
            'expired' => $query->where($expires, '<', today()),
            '60d' => $query->whereBetween($expires, [today(), today()->addDays(60)]),
            '6m' => $query->where($expires, '>', today()->addDays(60))->where($expires, '<=', today()->addMonths(6)),
            'later' => $query->where($expires, '>', today()->addMonths(6)),
            default => $query,
        };
    }
}
