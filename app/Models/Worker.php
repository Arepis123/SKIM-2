<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

class Worker extends Model
{
    protected $guarded = [];

    /** Placeholder statuses until CLAB confirms its list. */
    public const STATUSES = [
        'active' => ['label' => 'Active', 'color' => 'green'],
        'inactive' => ['label' => 'Inactive', 'color' => 'zinc'],
    ];

    /** CLAB worker substatuses, each word capitalised; acronyms (M.I.P, PTM, VDR, 6P) stay in capitals. */
    public const SUBSTATUSES = [
        'Unknown',
        'Registered',
        'Accepted',
        'Rejected',
        'Available',
        'M.I.P',
        'Booked',
        'Hired',
        'Runaway',
        'Com/Deported',
        'Death',
        'Permit Expired',
        'Passport Expired',
        'Leave Without Notice',
        'Leave With Notice',
        'Unfit',
        'Cancel Permit',
        'Eviction',
        'Cancel Permit (6P)',
        'PTM (Pekerja Tidak Masuk)',
        'Rehiring',
        'Rekalibrasi',
        'Old Registered',
        'Others',
        'Com-Runaway',
        'Com-Unfit',
        'Com-VDR',
        'Renewal In-Progress',
        'Unfit-Runaway',
        'Runaway-VDR',
        'Runaway-Rekab',
        'Com-Repatriasi',
    ];

    /**
     * Substatuses that mean the worker is no longer working (status Inactive); every other one is Active.
     * Grouping confirmed by CLAB (6 Dec 2026).
     */
    public const INACTIVE_SUBSTATUSES = [
        'Rejected', 'Runaway', 'Com/Deported', 'Death', 'Leave Without Notice', 'Leave With Notice', 'Unfit',
        'Cancel Permit', 'Eviction', 'Cancel Permit (6P)', 'PTM (Pekerja Tidak Masuk)', 'Com-Runaway', 'Com-Unfit',
        'Com-VDR', 'Unfit-Runaway', 'Runaway-VDR', 'Runaway-Rekab', 'Com-Repatriasi',
    ];

    public static function statusForSubstatus(string $substatus): string
    {
        return in_array($substatus, self::INACTIVE_SUBSTATUSES, true) ? 'inactive' : 'active';
    }

    /** Why the worker can't move to $substatus, or null when it can. */
    public function substatusChangeProblem(string $substatus): ?string
    {
        return match (true) {
            ! in_array($substatus, self::SUBSTATUSES, true) => 'Unknown substatus.',
            $substatus === $this->substatus => "Already {$substatus}.",
            default => null,
        };
    }

    /** Record the change in the worker's status history and apply it (status follows the substatus). */
    public function changeSubstatus(string $substatus, string $reason, string $by): void
    {
        $status = self::statusForSubstatus($substatus);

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

        // A worker who stops working leaves any outsource contract they were on.
        if ($status === 'inactive') {
            WorkerContract::endFor($this, today(), "No longer working: {$substatus}.");
        }
    }

    public function statusChanges(): HasMany
    {
        return $this->hasMany(WorkerStatusChange::class)->latest('changed_at');
    }

    public function leaveApplications(): HasMany
    {
        return $this->hasMany(LeaveApplication::class)->latest('leave_from');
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

    /** The most years a foreign worker may work in Malaysia, counted from the entry date (Normal and Outsource alike). */
    public const MAX_YEARS_IN_MALAYSIA = 13;

    /** Months before the 13-year limit when SKIM starts warning. */
    public const WORK_LIMIT_WARNING_MONTHS = 12;

    /**
     * Months after a work permit expired when CLAB lodges a police report for a worker still on record as active:
     * by then they are likely to have run away. The report sets them to POLICE_REPORT_SUBSTATUS (Inactive).
     */
    public const POLICE_REPORT_AFTER_MONTHS = 2;

    public const POLICE_REPORT_SUBSTATUS = 'Cancel Permit';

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

    /** Source countries approved for the construction sector. */
    public const NATIONALITIES = [
        'Bangladesh', 'Cambodia', 'India', 'Indonesia', 'Kazakhstan', 'Laos', 'Myanmar', 'Nepal',
        'Pakistan', 'Philippines', 'Sri Lanka', 'Thailand', 'Turkmenistan', 'Uzbekistan', 'Vietnam',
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

    /** CIDB construction trades (code => name). Placeholder list until CLAB confirms it. */
    public const WORK_TRADES = [
        'GW' => 'General Worker',
        'BL' => 'Bricklayer',
        'BB' => 'Bar Bender',
        'CP' => 'Carpenter',
        'CC' => 'Concretor',
        'PL' => 'Plasterer',
        'TL' => 'Tiler',
        'PT' => 'Painter',
        'SC' => 'Scaffolder',
        'WD' => 'Welder',
        'PB' => 'Plumber',
        'EW' => 'Electrical Wireman',
        'MO' => 'Machine Operator',
    ];

    protected function casts(): array
    {
        return [
            'permit_expires_at' => 'date',
            'passport_expires_at' => 'date',
            'entered_at' => 'date',
            'date_of_birth' => 'date',
            'scc_accredited_at' => 'date',
            'green_card_expires_at' => 'date',
            'contract_expires_at' => 'date',
            'cv_expires_at' => 'date',
            'cv_fee_paid_at' => 'date',
            'salary' => 'decimal:2',
            'biometric_registered' => 'boolean',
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

    /** "GW – General Worker". */
    public function workTradeLabel(): ?string
    {
        if (! $this->work_trade) {
            return null;
        }

        return isset(self::WORK_TRADES[$this->work_trade]) ? $this->work_trade.' – '.self::WORK_TRADES[$this->work_trade] : $this->work_trade;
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
            ! $this->green_card_no => [false, 'Not registered'],
            $this->green_card_expires_at?->isPast() => [false, 'Expired '.$this->green_card_expires_at->format('d M Y')],
            default => [true, $this->green_card_expires_at ? 'Valid until '.$this->green_card_expires_at->format('d M Y') : 'Registered'],
        };

        return [
            'green_card' => ['label' => 'CIDB Green Card', 'ok' => $greenCard[0], 'note' => $greenCard[1]],
            'biometric' => ['label' => 'Biometric', 'ok' => $this->biometric_registered, 'note' => $this->biometric_registered ? 'Registered' : 'Not registered'],
            'skk' => ['label' => 'Skill certificate (SKK)', 'ok' => (bool) $this->scc_ref_no, 'note' => $this->scc_ref_no ? 'Accredited' : 'Not accredited'],
            'bank' => ['label' => 'Bank account', 'ok' => (bool) $this->bank_account_no, 'note' => $this->bank_account_no ? $this->bank_name : 'Not registered'],
            'socso' => ['label' => 'SOCSO', 'ok' => (bool) $this->socso_no, 'note' => $this->socso_no ? 'Registered' : 'Not registered'],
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
