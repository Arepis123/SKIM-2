<?php

namespace App\Support\Lists;

use App\Models\PermitRenewal;
use App\Models\PermitRenewalWorker;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/** Renewal > PLKS Renewal: every application to renew Normal workers' permits, from the counter or from e-CLAB (ListDefinition). */
class PermitRenewalList extends ListDefinition
{
    public const KEY = 'plks-renewals';

    public const TITLE = 'PLKS renewals';

    public const NOUN = 'renewal';

    public const MODULE = 'renewal';

    public const ROUTE = 'renewals.index';

    public const MODEL = PermitRenewal::class;

    public const ID = 'permit_renewals.id';

    public const FIRST = 'Workorder no.';

    /** "workorder_no" sorts by the order they were keyed in, as the numbers run on across the months. */
    public const SORTABLE = [
        'workorder_no' => 'permit_renewals.id', 'contractor' => 'contractors.name', 'clab_id' => 'contractors.clab_id',
        'workers_count' => 'permit_renewals.workers_count', 'submitted_at' => 'permit_renewals.submitted_at', 'completed_at' => 'permit_renewals.completed_at',
    ];

    public const COLUMNS = [
        'eclab_no' => 'eCLAB no.',
        'contractor' => 'Contractor',
        'clab_id' => 'CLAB ID',
        'nationality' => 'Nationality',
        'workers_count' => 'Workers',
        'renewed_count' => 'Renewed',
        'stage' => 'Stage',
        'submitted_at' => 'Submitted',
        'workorder_type' => 'Workorder type',
        'received_from' => 'Received from',
        'branch' => 'CLAB branch',
        'receipt_no' => 'Receipt no.',
        'attending_officer' => 'Attending officer',
        'person_in_charge' => 'Person in charge',
        'created_by' => 'Keyed in by',
        'ceo_approved_at' => 'Approved',
        'completed_at' => 'Completed',
        'days_open' => 'Days open',
    ];

    public const DEFAULT_COLUMNS = ['eclab_no', 'contractor', 'nationality', 'workers_count', 'renewed_count', 'stage', 'submitted_at'];

    public const NOTES = [
        'clab_id' => 'The contractor\'s',
        'renewed_count' => 'Workers JIM gave a new permit',
        'received_from' => 'e-CLAB or the counter',
        'receipt_no' => 'Official receipt no., or e-CLAB\'s payment ref. no.',
        'person_in_charge' => 'CLAB\'s',
        'ceo_approved_at' => 'When its last approval step was',
        'days_open' => 'Since submitted, until completed or closed',
    ];

    public const NUMERIC = ['workers_count', 'renewed_count', 'days_open'];

    /**
     * By workorder no., eCLAB no., contractor (name or CLAB ID), or a worker's name or passport no. Joined to the
     * contractor, to search and sort by it.
     *
     * @param  array{search: string, stage: string, tag: string, followUp: string, waiting: bool, sortBy: string, sortDirection: string}  $filters
     */
    public static function query(array $filters, User $user): Builder
    {
        $column = self::SORTABLE[$filters['sortBy']] ?? 'permit_renewals.submitted_at';
        $direction = $filters['sortDirection'] === 'asc' ? 'asc' : 'desc';
        $search = trim($filters['search']);
        $term = '%'.$search.'%';

        return self::withFigures(PermitRenewal::query()->select('permit_renewals.*'))
            ->join('contractors', 'contractors.id', '=', 'permit_renewals.contractor_id')
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('permit_renewals.workorder_no', 'like', $term)
                ->orWhere('permit_renewals.eclab_no', 'like', $term)
                ->orWhere('contractors.name', 'like', $term)
                ->orWhere('contractors.clab_id', 'like', $term)
                ->orWhereHas('workers', fn ($w) => $w->where('name', 'like', $term)->orWhere('passport_no', 'like', $term)->orWhere('new_passport_no', 'like', $term))))
            ->when(isset(PermitRenewal::STAGES[$filters['stage']]), fn ($q) => $q->atStage($filters['stage']))
            ->when(isset(Tag::COLORS[$filters['tag']]), fn ($q) => $q->taggedBy($user, $filters['tag']))
            ->when(isset(PermitRenewal::FOLLOW_UPS[$filters['followUp']]), fn ($q) => $q->followUp($filters['followUp']))
            ->when($filters['waiting'], fn ($q) => $q->waitingFor($user))
            ->orderBy($column, $direction)
            ->orderByDesc('permit_renewals.id');
    }

    public static function relations(array $columns): array
    {
        return ['contractor', ...(array_intersect(['stage', 'ceo_approved_at'], $columns) !== [] ? ['approvalRequest.steps'] : [])];
    }

    /** With the workers on hold and the nationality, as on the page. */
    public static function load(iterable $ids, array $columns): Collection
    {
        return self::withFigures(PermitRenewal::with(static::relations($columns)))
            ->findMany(collect($ids)->all())->keyBy('id')->toBase();
    }

    /** @param  PermitRenewal  $record */
    public static function first(Model $record): string
    {
        return $record->workorder_no;
    }

    /** @param  PermitRenewal  $renewal */
    public static function value(Model $renewal, string $column, string $dateFormat = 'Y-m-d'): string|int|null
    {
        $approval = $column === 'ceo_approved_at' ? $renewal->approvalRequest : null;

        return match ($column) {
            'eclab_no' => $renewal->eclab_no,
            'contractor' => $renewal->contractor->name,
            'clab_id' => $renewal->contractor->clab_id,
            'nationality' => $renewal->nationality,
            'workers_count' => $renewal->workers_count,
            'renewed_count' => $renewal->renewed_count,
            'stage' => $renewal->stageLabel().($renewal->held_count ? " · {$renewal->held_count} on hold" : ''),
            'workorder_type' => $renewal->workorderTypeLabel(),
            'received_from' => $renewal->channelLabel(),
            'branch' => $renewal->branch ? $renewal->branchLabel() : null,
            'receipt_no' => $renewal->receipt_no,
            'attending_officer' => $renewal->attending_officer,
            'person_in_charge' => $renewal->person_in_charge,
            'created_by' => $renewal->created_by,
            'ceo_approved_at' => $approval?->status === 'approved' ? $approval->decided_at?->format($dateFormat) : null,
            'submitted_at', 'completed_at' => $renewal->{$column}?->format($dateFormat),
            'days_open' => $renewal->hasEnded() ? null : (int) $renewal->submitted_at->diffInDays(today()),
            default => null,
        };
    }

    /** Each renewal's workers on hold, and their nationality: one application holds one (PermitRenewal::applicationsFor). */
    private static function withFigures(Builder $query): Builder
    {
        return $query
            ->withCount(['workers as held_count' => fn ($w) => $w->where('stage', 'approved')->whereNotNull('hold_reason')])
            ->addSelect(['nationality' => PermitRenewalWorker::query()->select('nationality')
                ->whereColumn('permit_renewal_workers.permit_renewal_id', 'permit_renewals.id')->orderBy('permit_renewal_workers.id')->limit(1)]);
    }
}
