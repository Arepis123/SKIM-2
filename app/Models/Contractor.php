<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A CLAB contractor. CLAB itself has a record too (CLAB_ID, as in the legacy system): it holds the workers that
 * contractors return to it, of either type, until a new contractor takes them, both by local transfer. It is not a
 * contractor: a global scope leaves it out of every query, so it is never listed or counted. Where it belongs (a
 * worker's employer, a transfer's sending or receiving side) the relation brings it back with includingClab().
 */
class Contractor extends Model
{
    protected $guarded = [];

    public const CLAB_ID = 'CLAB000000';

    /** CIDB grades, smallest contracts to largest. */
    public const CIDB_GRADES = ['G1', 'G2', 'G3', 'G4', 'G5', 'G6', 'G7'];

    /** The global scope leaving CLAB's own record out. */
    public const NOT_CLAB = 'not_clab';

    protected static function booted(): void
    {
        static::addGlobalScope(self::NOT_CLAB, fn (Builder $query) => $query->where(fn (Builder $q) => $q
            ->where('contractors.clab_id', '!=', self::CLAB_ID)
            ->orWhereNull('contractors.clab_id')));
    }

    /** Contractors, and CLAB's own record. */
    public static function includingClab(): Builder
    {
        return static::withoutGlobalScope(self::NOT_CLAB);
    }

    /** CLAB's own record, made the first time it is needed. */
    public static function clab(): self
    {
        return static::includingClab()->firstOrCreate(['clab_id' => self::CLAB_ID], [
            'name' => 'CLAB', 'registration_no' => '—', 'ssm_no' => '—', 'cidb_grade' => '—', 'state' => 'Kuala Lumpur',
            'hq_city' => 'Kuala Lumpur', 'pic_name' => 'CLAB Operation', 'phone' => '—', 'status' => 'active',
            'membership_status' => 'active', 'registered_at' => '2000-01-01',
        ]);
    }

    public function isClab(): bool
    {
        return $this->clab_id === self::CLAB_ID;
    }

    /** CLAB's own record opens like a contractor's (the workers it holds are listed there). */
    public function resolveRouteBindingQuery($query, $value, $field = null)
    {
        return parent::resolveRouteBindingQuery($query->withoutGlobalScope(self::NOT_CLAB), $value, $field);
    }

    protected function casts(): array
    {
        return [
            'registered_at' => 'date',
            'cidb_expires_at' => 'date',
            'membership_expires_at' => 'date',
            'cidb_specializations' => 'array',
        ];
    }

    /** Directors (or the owner, for an Enterprise), most senior first. */
    public function directors(): HasMany
    {
        return $this->hasMany(Director::class)->orderBy('id');
    }

    /** Status history, newest first. */
    public function statusChanges(): HasMany
    {
        return $this->hasMany(StatusChange::class)->latest('changed_at')->latest('id');
    }

    /** Special pass applications, newest first. */
    public function specialPassApplications(): HasMany
    {
        return $this->hasMany(SpecialPassApplication::class)->latest('applied_at')->latest('id');
    }

    /** Individual workers' special passes. */
    public function specialPasses(): HasMany
    {
        return $this->hasMany(SpecialPass::class);
    }

    /** IDs of workers who already have an open special pass (SpecialPass::isOpen), but for those on application $except. */
    public function workerIdsWithOpenPass(?int $except = null): array
    {
        return $this->specialPasses()->with('application')->when($except, fn ($q) => $q->where('application_id', '!=', $except))->get()
            ->filter(fn (SpecialPass $p) => $p->isOpen())
            ->pluck('worker_id')->filter()->unique()->values()->all();
    }

    /** Foreign workers on record (prototype: a sample of the headcount). */
    public function workerRecords(): HasMany
    {
        return $this->hasMany(Worker::class)->orderBy('name');
    }

    /** Shown as "changed by" when SKIM changes a status itself. */
    public const SYSTEM_USER = 'SKIM (automatic)';

    /** Workers whose permit has expired and has not been updated with CLAB. */
    public function workersWithExpiredPermits(): HasMany
    {
        // Normal and outsourced workers alike: permits are the contractor's to renew. A worker who has left no longer needs one.
        return $this->workerRecords()->where('status', 'active')->whereDate('permit_expires_at', '<', today())->reorder('permit_expires_at');
    }

    /**
     * CLAB rule: an active contractor with any worker permit expired and not updated is suspended.
     * Returns true when the contractor was suspended.
     */
    public function suspendForExpiredPermits(): bool
    {
        $count = $this->workersWithExpiredPermits()->count();

        if ($this->status !== 'active' || $count === 0) {
            return false;
        }

        $this->statusChanges()->create([
            'from_status' => 'active',
            'to_status' => 'suspended',
            'reason' => "Worker permit expired without an update to CLAB ({$count} ".str('worker')->plural($count).').',
            'changed_by' => self::SYSTEM_USER,
            'changed_at' => now(),
        ]);
        $this->update(['status' => 'suspended']);

        return true;
    }

    /** Documents, newest first. */
    public function documents(): HasMany
    {
        return $this->hasMany(ContractorDocument::class)->latest('uploaded_at')->latest('id');
    }

    /** Annual CLAB membership fee (RM) by CIDB grade. Prototype figures. */
    /** Membership terms CLAB offers (renewed outside SKIM): years => fee in RM. */
    public const MEMBERSHIP_TERMS = [1 => 20, 2 => 40, 3 => 50, 4 => 70, 5 => 90, 10 => 170, 12 => 200];

    /** Renewal emails sent from SKIM, newest first. */
    public function membershipReminders(): HasMany
    {
        return $this->hasMany(MembershipReminder::class)->latest('sent_at')->latest('id');
    }

    /** Paid membership terms, newest first. */
    public function membershipRenewals(): HasMany
    {
        return $this->hasMany(MembershipRenewal::class)->orderByDesc('starts_at');
    }

    /**
     * The contractor's status in SKIM. No Pending: a contractor reaches SKIM from e-CLAB already approved, with its
     * CLAB membership paid (approval happens in e-CLAB). Suspended is SKIM's own rule (suspendForExpiredPermits()).
     */
    public const STATUSES = [
        'active' => ['label' => 'Active', 'color' => 'green'],
        'suspended' => ['label' => 'Suspended', 'color' => 'red'],
        'expired' => ['label' => 'Expired', 'color' => 'zinc'],
    ];

    /**
     * Why this contractor can't be moved to $to, or null when it can.
     * Shared by the contractor page and bulk Change Status, so both follow the same rules.
     */
    public function statusChangeProblem(string $to): ?string
    {
        if (! array_key_exists($to, self::STATUSES)) {
            return 'Unknown status.';
        }

        if ($to === $this->status) {
            return 'Already '.self::STATUSES[$to]['label'].'.';
        }

        // A suspension for expired permits can only be lifted once every permit is updated with CLAB.
        if ($to === 'active' && ($expired = $this->workersWithExpiredPermits()->count())) {
            return "{$expired} ".str('worker')->plural($expired).' still '.($expired === 1 ? 'has an' : 'have').' expired permit. Update the permits with CLAB before reactivating.';
        }

        return null;
    }

    /** Record the change in the status history and apply it. Check statusChangeProblem() first. */
    public function changeStatus(string $to, string $reason, string $by): void
    {
        $this->statusChanges()->create([
            'from_status' => $this->status,
            'to_status' => $to,
            'reason' => trim($reason),
            'changed_by' => $by,
            'changed_at' => now(),
        ]);

        $this->update(['status' => $to]);
        $this->unsetRelation('statusChanges');
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status]['label'] ?? ucfirst($this->status);
    }

    public function statusColor(): string
    {
        return self::STATUSES[$this->status]['color'] ?? 'zinc';
    }

    public const MEMBERSHIP_STATUSES = [
        'active' => ['label' => 'Active', 'color' => 'green'],
        'expired' => ['label' => 'Inactive', 'color' => 'red'],
    ];

    /**
     * CIDB membership as its expiry date (cidb_expires_at) puts it: active until the day it expires, that day included,
     * then inactive. One coming up is active here; expiringSoon() finds those. Labelled like CLAB membership.
     */
    public const CIDB_STATUSES = [
        'valid' => ['label' => 'Active', 'color' => 'green'],
        'expired' => ['label' => 'Inactive', 'color' => 'red'],
        'unknown' => ['label' => 'No expiry date', 'color' => 'zinc'],
    ];

    /** Contractors whose CIDB membership is $status, a key of CIDB_STATUSES. */
    public function scopeCidbStatus(Builder $query, string $status): Builder
    {
        return match ($status) {
            'valid' => $query->where('contractors.cidb_expires_at', '>=', today()),
            'expired' => $query->where('contractors.cidb_expires_at', '<', today()),
            'unknown' => $query->whereNull('contractors.cidb_expires_at'),
            default => $query,
        };
    }

    public function membershipLabel(): string
    {
        return self::MEMBERSHIP_STATUSES[$this->membership_status]['label'] ?? ucfirst($this->membership_status);
    }

    public function membershipColor(): string
    {
        return self::MEMBERSHIP_STATUSES[$this->membership_status]['color'] ?? 'zinc';
    }

    public function hqLocation(): string
    {
        return collect([$this->hq_city, $this->state])->filter()->implode(', ');
    }

    /** CIDB specializations as code => name, sorted by category then number. */
    public function specializations(): array
    {
        $names = config('cidb.specializations');

        return collect($this->cidb_specializations ?? [])
            ->sortBy(fn ($code) => [array_search(self::categoryOf($code), array_keys(config('cidb.categories'))), (int) preg_replace('/\D/', '', $code)])
            ->mapWithKeys(fn ($code) => [$code => $names[$code] ?? $code])
            ->all();
    }

    /** CIDB categories (code => name) implied by the specializations, e.g. ['B' => 'Building']. */
    public function categories(): array
    {
        $codes = collect($this->cidb_specializations ?? [])->map(fn ($code) => self::categoryOf($code))->unique()->all();

        return array_intersect_key(config('cidb.categories'), array_flip($codes));
    }

    /** "CE11" → "CE". */
    public static function categoryOf(string $specialization): string
    {
        return preg_replace('/\d+$/', '', $specialization);
    }

    /** HQ address as display lines: street lines, then "postcode city", then state. */
    public function hqAddressLines(): array
    {
        return array_values(array_filter([
            $this->address_line_1,
            $this->address_line_2,
            trim($this->postcode.' '.$this->hq_city),
            $this->state,
        ]));
    }

    /** "expired", "soon" (within 60 days) or null — used to colour expiry dates. */
    public static function expiryTone($date): ?string
    {
        if (! $date) {
            return null;
        }

        return match (true) {
            $date->isPast() => 'expired',
            $date->lte(now()->addDays(60)) => 'soon',
            default => null,
        };
    }

    /**
     * CLAB membership or CIDB registration expiring within 60 days, today and the 60th day included.
     * Shared by the contractor list filter, the daily alert and the badge on the Home box.
     */
    public function scopeExpiringSoon(Builder $query): Builder
    {
        $window = [today(), today()->addDays(60)];

        return $query->where(fn (Builder $q) => $q
            ->whereBetween('contractors.membership_expires_at', $window)
            ->orWhereBetween('contractors.cidb_expires_at', $window));
    }

    /**
     * Adds active_workers, each contractor's number of active workers, for ranking contractors by size. The workers
     * are counted once for every contractor and joined, not counted again for each of thousands of contractors.
     */
    public function scopeWithActiveWorkerCount(Builder $query): Builder
    {
        $activeWorkers = Worker::where('status', 'active')->selectRaw('contractor_id, count(*) as total')->groupBy('contractor_id');

        return $query->leftJoinSub($activeWorkers, 'active', 'active.contractor_id', '=', 'contractors.id')
            ->select('contractors.*')
            ->selectRaw('coalesce(active.total, 0) as active_workers');
    }
}
