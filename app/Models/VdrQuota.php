<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A quota approval: how many workers may be brought in, and until when (valid up to and including its expiry
 * date). Three kinds, as on the legacy Quota page:
 * - client: the contractor's own approval from KDN, one per workorder. Every worker in the workorder's batches
 *   uses one of its places for good, but for a batch rejected in approval whose places were given back.
 * - act446: the workorder's Act 446 approval, for the accommodation its workers will live in. It comes with the
 *   client quota (the same approval and count until staff change it); a workorder has the places both allow.
 * - clab: CLAB's own approval from KDN, which batches are submitted to FWCMS under. General ("CLAB", for any
 *   contractor, sometimes for one source country) or "case to case" (for one contractor). Each worker of a
 *   batch submitted under it uses one of its places.
 */
class VdrQuota extends Model
{
    protected $guarded = [];

    /** Days before expiry when the quota counts as expiring soon. */
    public const EXPIRING_WITHIN = 60;

    public const KINDS = [
        'clab' => ['label' => 'CLAB', 'description' => "CLAB's own quota approvals from KDN. Batches are submitted to FWCMS under one of them."],
        'client' => ['label' => 'Client', 'description' => "Each contractor's own quota approval, one per workorder."],
        'act446' => ['label' => '446', 'description' => "Each workorder's Act 446 approval, for the accommodation its workers will live in."],
    ];

    /** A CLAB quota's type. */
    public const CLAB_TYPES = ['clab' => 'CLAB', 'case_to_case' => 'Case to case'];

    /** Where a quota stands (the Quota page filter). */
    public const STATES = [
        'open' => 'Places left',
        'expiring' => 'Expiring within '.self::EXPIRING_WITHIN.' days',
        'used_up' => 'Used up',
        'expired' => 'Expired',
    ];

    /** Workers using a quota's places, for queries on vdr_quotas: in its workorder's batches, or submitted under it. */
    private const USED_SQL = "(case when vdr_quotas.kind = 'clab'
        then (select count(*) from vdr_batch_workers inner join vdr_batches on vdr_batches.id = vdr_batch_workers.vdr_batch_id where vdr_batches.clab_quota_id = vdr_quotas.id)
        else (select count(*) from vdr_batch_workers inner join vdr_batches on vdr_batches.id = vdr_batch_workers.vdr_batch_id where vdr_batches.vdr_workorder_id = vdr_quotas.vdr_workorder_id and vdr_batches.places_released_at is null) end)";

    protected function casts(): array
    {
        return ['approved_at' => 'date', 'expires_at' => 'date'];
    }

    public function workorder(): BelongsTo
    {
        return $this->belongsTo(VdrWorkorder::class, 'vdr_workorder_id');
    }

    /** A case-to-case CLAB quota's contractor. */
    public function contractor(): BelongsTo
    {
        return $this->belongsTo(Contractor::class);
    }

    /** Batches submitted to FWCMS under this CLAB quota. */
    public function clabBatches(): HasMany
    {
        return $this->hasMany(VdrBatch::class, 'clab_quota_id');
    }

    public function scopeOfKind(Builder $query, string $kind): Builder
    {
        return $query->where('vdr_quotas.kind', $kind);
    }

    /** Quotas whose places are in $state (a STATES key). */
    public function scopeInState(Builder $query, string $state): Builder
    {
        $today = today()->toDateString();

        return match ($state) {
            'open' => $query->whereDate('vdr_quotas.expires_at', '>=', $today)->whereRaw(self::USED_SQL.' < vdr_quotas.approved_count'),
            'expiring' => $query->whereDate('vdr_quotas.expires_at', '>=', $today)
                ->whereDate('vdr_quotas.expires_at', '<=', today()->addDays(self::EXPIRING_WITHIN)->toDateString())
                ->whereRaw(self::USED_SQL.' < vdr_quotas.approved_count'),
            'used_up' => $query->whereRaw(self::USED_SQL.' >= vdr_quotas.approved_count'),
            'expired' => $query->whereDate('vdr_quotas.expires_at', '<', $today),
            default => $query,
        };
    }

    /**
     * Valid quotas with places left (state 'open', or 'expiring': open and expiring soon) of each kind: how many, and
     * their places left added up in the database.
     *
     * @return array<string, array{quotas: int, places: int}>
     */
    public static function openByKind(string $state = 'open'): array
    {
        return static::inState($state)->toBase()
            ->selectRaw('vdr_quotas.kind, count(*) as quotas, sum(vdr_quotas.approved_count - '.self::USED_SQL.') as places')
            ->groupBy('vdr_quotas.kind')
            ->get()
            ->mapWithKeys(fn (object $row) => [$row->kind => ['quotas' => (int) $row->quotas, 'places' => (int) $row->places]])
            ->all();
    }

    /** Not expired, used up or not. */
    public function scopeValid(Builder $query): Builder
    {
        return $query->whereDate('vdr_quotas.expires_at', '>=', today()->toDateString());
    }

    /**
     * The valid quotas of $kind (a KINDS key) added up: places approved, used and left.
     *
     * @return array{quotas: int, total: int, used: int, balance: int}
     */
    public static function totals(string $kind): array
    {
        $sums = static::ofKind($kind)->valid()->toBase()->selectRaw('count(*) as quotas, sum(vdr_quotas.approved_count) as total')->first();
        // As USED_SQL, but counted once for all of them: far quicker than quota by quota
        $used = static::ofKind($kind)->valid()->toBase()
            ->when($kind === 'clab',
                fn ($query) => $query->join('vdr_batches', 'vdr_batches.clab_quota_id', '=', 'vdr_quotas.id'),
                fn ($query) => $query->join('vdr_batches', 'vdr_batches.vdr_workorder_id', '=', 'vdr_quotas.vdr_workorder_id')->whereNull('vdr_batches.places_released_at'))
            ->join('vdr_batch_workers', 'vdr_batch_workers.vdr_batch_id', '=', 'vdr_batches.id')
            ->count();

        return ['quotas' => (int) $sums->quotas, 'total' => (int) $sums->total, 'used' => $used, 'balance' => max(0, $sums->total - $used)];
    }

    /** With the number of places used, as used_count (see used()). */
    public function scopeWithUsed(Builder $query): Builder
    {
        return $query->addSelect(['vdr_quotas.*'])->selectRaw(self::USED_SQL.' as used_count');
    }

    /**
     * CLAB quotas a batch can be submitted to FWCMS under: valid, for any contractor (and its country, if it is
     * for one) or case to case for the batch's contractor, with places left for all its workers.
     */
    public function scopeAvailableFor(Builder $query, VdrBatch $batch): Builder
    {
        return $query->ofKind('clab')->inState('open')
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('type', 'clab')->where(fn ($q) => $q->whereNull('country')->orWhere('country', $batch->country)))
                ->orWhere(fn ($q) => $q->where('type', 'case_to_case')->where('contractor_id', $batch->workorder->contractor_id)))
            ->whereRaw(self::USED_SQL.' + ? <= vdr_quotas.approved_count', [$batch->workers()->count()]);
    }

    public function isClab(): bool
    {
        return $this->kind === 'clab';
    }

    /** Places used (uses withUsed() when it was loaded). */
    public function used(): int
    {
        if (isset($this->attributes['used_count'])) {
            return (int) $this->attributes['used_count'];
        }

        return $this->isClab()
            ? VdrBatchWorker::whereHas('batch', fn ($q) => $q->where('clab_quota_id', $this->id))->count()
            : VdrBatchWorker::whereHas('batch', fn ($q) => $q->where('vdr_workorder_id', $this->vdr_workorder_id)->whereNull('places_released_at'))->count();
    }

    /** Places still free. */
    public function balance(): int
    {
        return max(0, $this->approved_count - $this->used());
    }

    public function isExpired(): bool
    {
        return $this->expires_at->lt(today());
    }

    /** "expired", "soon" (within EXPIRING_WITHIN days) or null: colours the expiry date. */
    public function expiryTone(): ?string
    {
        return match (true) {
            $this->isExpired() => 'expired',
            $this->expires_at->lte(today()->addDays(self::EXPIRING_WITHIN)) => 'soon',
            default => null,
        };
    }

    /** "CLAB", "Case to case", or the contractor's CIDB grade for a client or 446 quota (as the legacy list shows). */
    public function typeLabel(): string
    {
        return $this->isClab()
            ? (self::CLAB_TYPES[$this->type] ?? '—')
            : ($this->workorder?->contractor?->cidb_grade ?? '—');
    }

    /** Who may use it: the contractor (client, 446, case to case) or any contractor, perhaps from one country. */
    public function forWhom(): string
    {
        return match (true) {
            ! $this->isClab() => $this->workorder?->contractor?->name ?? '—',
            $this->type === 'case_to_case' => $this->contractor?->name ?? '—',
            default => 'Any contractor'.($this->country ? ', workers from '.$this->country : ''),
        };
    }

    /** "KDN/20415/QBGD350236 (500, until 17 Mar 2027)": for picking a CLAB quota. */
    public function optionLabel(): string
    {
        return $this->approval_no.' · '.$this->balance().' of '.$this->approved_count.' left · until '.$this->expires_at->format('d M Y');
    }
}
