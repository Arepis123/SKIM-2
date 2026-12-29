<?php

namespace App\Models;

use App\Models\Concerns\HasTags;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * VDR workorder: one contractor's file for bringing in new foreign workers, under the contractor's quota
 * approval (a client VdrQuota) and its Act 446 approval. Workers are applied for in batches (VdrBatch). Every
 * worker in a batch uses one place in both for good: a worker who does not turn up (PTM) does not give it back,
 * and a replacement batch uses places too. Only taking a worker out of a batch that is still a draft gives the
 * place back, or closing off a batch rejected in approval, which never reached FWCMS, if whoever does so chooses
 * (vdr_batches.places_released_at). The workorder has the places both approvals allow, so the lower count is the limit.
 *
 * Worker type (Worker::TYPES): a workorder is for Normal workers or for Outsource workers, never both (the legacy
 * system kept them in separate modules). Its batches are of that type, and so are the workers they hand over to Labour.
 */
class VdrWorkorder extends Model
{
    use HasTags;

    protected $guarded = [];

    /** What each worker type means for a workorder, for the form and the list's tabs (keys as Worker::TYPES). */
    public const WORKER_TYPE_NOTES = [
        'normal' => "The contractor's own workers. The contractor pays their salary directly.",
        'outsource' => "Placed with the contractor on CLAB's contract. The contractor pays their salary through CLAB's e-Salary system, and CLAB pays them.",
    ];

    /** The first workorder's running number. */
    private const FIRST_NO = 100101;

    /** Quota places used in a workorder, for queries on the workorders table. */
    private const USED_SQL = '(select count(*) from vdr_batch_workers inner join vdr_batches on vdr_batches.id = vdr_batch_workers.vdr_batch_id where vdr_batches.vdr_workorder_id = vdr_workorders.id and vdr_batches.places_released_at is null)';

    /** The places a workorder has: the lower of its quota and Act 446 counts, for queries on the workorders table. */
    private const APPROVED_SQL = "(select min(approved_count) from vdr_quotas where vdr_quotas.vdr_workorder_id = vdr_workorders.id and vdr_quotas.kind in ('client', 'act446'))";

    /** Where a workorder's quota stands (for the list's filter). */
    public const QUOTA_STATES = [
        'open' => 'Places left',
        'expiring' => 'Expiring within '.VdrQuota::EXPIRING_WITHIN.' days',
        'used_up' => 'Used up',
        'expired' => 'Expired',
    ];

    /**
     * The basic required documents from the company, as on the legacy workorder page: each is ticked off with the
     * date it was received (documents_received). The agreement with CLAB is only for a new employer.
     */
    public const REQUIRED_DOCUMENTS = [
        'mohr_approval' => ['label' => 'Surat Kelulusan Asal dari Kementerian Sumber Manusia', 'note' => null],
        'company_rep' => [
            'label' => 'Surat Wakil Syarikat',
            'note' => 'Surat Wakil Majikan, salinan IC wakil syarikat dan penyata KWSP (1 bulan terkini), atau pengarah/pemilik syarikat (salinan IC pengarah/pemilik syarikat)',
        ],
        'agreement' => [
            'label' => 'Perjanjian Penyediaan Pekerja Binaan Asing antara CLAB dan Syarikat (2 set)',
            'note' => 'Berserta Akujanji Majikan. Bagi majikan baru sahaja.',
        ],
    ];

    protected function casts(): array
    {
        return ['submitted_at' => 'date', 'documents_received' => 'array'];
    }

    public function isOutsource(): bool
    {
        return $this->worker_type === 'outsource';
    }

    public function workerTypeLabel(): string
    {
        return Worker::TYPES[$this->worker_type] ?? ucfirst($this->worker_type);
    }

    public function contractor(): BelongsTo
    {
        return $this->belongsTo(Contractor::class);
    }

    /** The contractor's quota approval. */
    public function quota(): HasOne
    {
        return $this->hasOne(VdrQuota::class)->withAttributes(['kind' => 'client']);
    }

    /** The Act 446 approval for the workers' accommodation. */
    public function act446Quota(): HasOne
    {
        return $this->hasOne(VdrQuota::class)->withAttributes(['kind' => 'act446']);
    }

    /** Batches in the order they were registered. */
    public function batches(): HasMany
    {
        return $this->hasMany(VdrBatch::class)->orderBy('batch_no');
    }

    public function latestBatch(): HasOne
    {
        return $this->hasOne(VdrBatch::class)->ofMany('batch_no', 'max');
    }

    /** The workorder's own tracking log (its batches keep their own), newest first. */
    public function logs(): HasMany
    {
        return $this->hasMany(VdrLog::class)->whereNull('vdr_batch_id')->latest('logged_at')->latest('id');
    }

    /** The workorder's own documents (each batch keeps its own), newest first. */
    public function documents(): HasMany
    {
        return $this->hasMany(VdrDocument::class)->whereNull('vdr_batch_id')->latest('uploaded_at')->latest('id');
    }

    /** @return array{on: string, by: string}|null when a required document (REQUIRED_DOCUMENTS) was received, and who ticked it off */
    public function documentReceived(string $key): ?array
    {
        return $this->documents_received[$key] ?? null;
    }

    /** Every worker using one of its places, in all batches: not those of a batch whose places were given back. */
    public function workers(): HasManyThrough
    {
        return $this->hasManyThrough(VdrBatchWorker::class, VdrBatch::class)->whereNull('vdr_batches.places_released_at');
    }

    /**
     * "100142/05/26": the running number, then the month and year it was submitted. VDR workorders and PLKS renewals
     * share the one sequence, as all workorders did in legacy.
     */
    public static function nextWorkorderNo(CarbonInterface $submittedAt): string
    {
        $last = static::query()->pluck('workorder_no')->merge(PermitRenewal::query()->pluck('workorder_no'))->merge(OutsourceRenewal::query()->pluck('workorder_no'))
            ->map(fn (string $no) => (int) Str::before($no, '/'))->max() ?? 0;

        return max($last + 1, self::FIRST_NO).'/'.$submittedAt->format('m/y');
    }

    /** Workers applied for so far, in every batch (uses withCount('workers') when it was loaded). */
    public function quotaUsed(): int
    {
        return $this->workers_count ?? $this->workers()->count();
    }

    /** The places the workorder has: the quota's count, or the Act 446 count if lower. */
    public function quotaApproved(): int
    {
        $client = $this->quota?->approved_count ?? 0;

        return $this->act446Quota ? min($client, $this->act446Quota->approved_count) : $client;
    }

    /** Whether the Act 446 approval allows fewer workers than the quota. */
    public function isLimitedBy446(): bool
    {
        return $this->quota && $this->act446Quota && $this->act446Quota->approved_count < $this->quota->approved_count;
    }

    /** Places still free in the quota. */
    public function quotaLeft(): int
    {
        return max(0, $this->quotaApproved() - $this->quotaUsed());
    }

    /** Why no more workers can be applied for now, or null. */
    public function quotaProblem(): ?string
    {
        return match (true) {
            ! $this->quota => 'This workorder has no quota approval.',
            $this->quota->isExpired() => 'The quota approval expired on '.$this->quota->expires_at->format('d M Y').'.',
            $this->quotaLeft() === 0 => $this->isLimitedBy446()
                ? 'The Act 446 approval is used up: all '.$this->quotaApproved().' workers it allows have been applied for.'
                : 'The quota is used up: all '.$this->quotaApproved().' approved workers have been applied for.',
            default => null,
        };
    }

    /** Why $count more workers can't be applied for, or null. */
    public function takeProblem(int $count): ?string
    {
        if ($problem = $this->quotaProblem()) {
            return $problem;
        }

        $left = $this->quotaLeft();

        return $count > $left
            ? 'Only '.$left.' '.str('place')->plural($left).' left in the quota, and '.$count.' '.str('worker')->plural($count).' selected.'
            : null;
    }

    /**
     * Places left after each batch, in registration order (uses withCount('workers') on the batches).
     *
     * @return array<int, int> batch ID => places left after it
     */
    public function quotaLeftAfterEachBatch(): array
    {
        $used = 0;
        $left = [];
        foreach ($this->batches as $batch) {
            $used += $batch->placesUsed();
            $left[$batch->id] = max(0, $this->quotaApproved() - $used);
        }

        return $left;
    }

    /** The places left in every workorder that has some (quota state 'open'), added up in the database. */
    public static function openPlacesLeft(): int
    {
        return (int) self::quotaState('open')->sum(DB::raw(self::APPROVED_SQL.' - '.self::USED_SQL));
    }

    /** Workorders whose quota is in $state (a QUOTA_STATES key). */
    public function scopeQuotaState(Builder $query, string $state): Builder
    {
        $today = today()->toDateString();
        $placesLeft = fn (Builder $q) => $q->whereRaw(self::USED_SQL.' < '.self::APPROVED_SQL);

        return match ($state) {
            'open' => $placesLeft($query->whereHas('quota', fn ($q) => $q->whereDate('expires_at', '>=', $today))),
            'expiring' => $placesLeft($query->whereHas('quota', fn ($q) => $q->whereDate('expires_at', '>=', $today)
                ->whereDate('expires_at', '<=', today()->addDays(VdrQuota::EXPIRING_WITHIN)->toDateString()))),
            'used_up' => $query->has('quota')->whereRaw(self::USED_SQL.' >= '.self::APPROVED_SQL),
            'expired' => $query->whereHas('quota', fn ($q) => $q->whereDate('expires_at', '<', $today)),
            default => $query,
        };
    }
}
