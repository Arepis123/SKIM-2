<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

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
     * Normal: the contractor is fully responsible, including permit and passport renewal.
     * Outsource: CLAB is fully responsible.
     */
    public const TYPES = [
        'normal' => 'Normal',
        'outsource' => 'Outsource',
    ];

    public const GENDERS = ['male' => 'Male', 'female' => 'Female'];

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

    public function contractor(): BelongsTo
    {
        return $this->belongsTo(Contractor::class);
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
