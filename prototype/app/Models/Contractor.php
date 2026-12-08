<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Contractor extends Model
{
    protected $guarded = [];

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

    /** IDs of workers who already have a pending or in-force special pass. */
    public function workerIdsWithOpenPass(): array
    {
        return $this->specialPasses()->with('application')->get()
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
        // Only active, normal workers count: an outsourced worker's permit is CLAB's responsibility,
        // and a worker who has left no longer needs one.
        return $this->workerRecords()->where('status', 'active')->where('type', 'normal')->whereDate('permit_expires_at', '<', today())->reorder('permit_expires_at');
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

    public const STATUSES = [
        'active' => ['label' => 'Active', 'color' => 'green'],
        'pending' => ['label' => 'Pending', 'color' => 'amber'],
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
        'active' => ['label' => 'Member', 'color' => 'green'],
        'pending' => ['label' => 'Pending', 'color' => 'amber'],
        'expired' => ['label' => 'Expired', 'color' => 'red'],
    ];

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
}
