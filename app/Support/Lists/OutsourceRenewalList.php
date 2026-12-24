<?php

namespace App\Support\Lists;

use App\Models\OutsourceRenewal;
use App\Models\PaymentRequest;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** Renewal > Outsource Renewal: every renewal of CLAB's outsource workers' permits, an arrival batch at a time (ListDefinition). */
class OutsourceRenewalList extends ListDefinition
{
    public const KEY = 'outsource-renewals';

    public const TITLE = 'Outsource renewals';

    public const NOUN = 'renewal';

    public const MODULE = 'renewal';

    public const ROUTE = 'outsource-renewals.index';

    public const MODEL = OutsourceRenewal::class;

    public const ID = 'outsource_renewals.id';

    public const FIRST = 'Workorder no.';

    /** "workorder_no" sorts by the order they were keyed in, as the numbers run on across the months. */
    public const SORTABLE = [
        'workorder_no' => 'outsource_renewals.id', 'batch' => 'outsource_renewals.arrival_batch_no', 'nationality' => 'outsource_renewals.nationality',
        'workers_count' => 'outsource_renewals.workers_count', 'submitted_at' => 'outsource_renewals.submitted_at', 'completed_at' => 'outsource_renewals.completed_at',
    ];

    public const COLUMNS = [
        'batch' => 'Arrival batch',
        'nationality' => 'Nationality',
        'workers_count' => 'Workers',
        'renewed_count' => 'Renewed',
        'permits_end_on' => 'Permits end',
        'stage' => 'Stage',
        'submitted_at' => 'Opened',
        'person_in_charge' => 'Person in charge',
        'created_by' => 'Opened by',
        'ceo_approved_at' => 'Approved',
        'completed_at' => 'Completed',
        'days_open' => 'Days open',
    ];

    public const DEFAULT_COLUMNS = ['batch', 'nationality', 'workers_count', 'renewed_count', 'permits_end_on', 'stage', 'submitted_at'];

    public const NOTES = [
        'batch' => 'The batch the workers arrived in, and when',
        'renewed_count' => 'Workers given a new permit',
        'permits_end_on' => 'The first of its workers\' permits to end',
        'person_in_charge' => 'CLAB\'s',
        'ceo_approved_at' => 'When its last approval step was',
        'days_open' => 'Since opened, until completed or closed',
    ];

    public const NUMERIC = ['workers_count', 'renewed_count', 'days_open'];

    /**
     * By workorder no., batch no. ("21" or "Batch 21"), nationality, or a worker's name or passport no.
     *
     * @param  array{search: string, stage: string, tag: string, followUp: string, waiting: bool, sortBy: string, sortDirection: string}  $filters
     */
    public static function query(array $filters, User $user): Builder
    {
        $column = self::SORTABLE[$filters['sortBy']] ?? 'outsource_renewals.submitted_at';
        $direction = $filters['sortDirection'] === 'asc' ? 'asc' : 'desc';
        $search = trim($filters['search']);
        $term = '%'.$search.'%';

        return self::withFigures(OutsourceRenewal::query())
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('outsource_renewals.workorder_no', 'like', $term)
                ->orWhere('outsource_renewals.nationality', 'like', $term)
                ->when(preg_match('/^(batch\s*)?(\d+)$/i', $search, $batch) === 1, fn ($q) => $q->orWhere('outsource_renewals.arrival_batch_no', (int) $batch[2]))
                ->orWhereHas('workers', fn ($w) => $w->where('name', 'like', $term)->orWhere('passport_no', 'like', $term))))
            ->when(isset(OutsourceRenewal::STAGES[$filters['stage']]), fn ($q) => $q->atStage($filters['stage']))
            ->when(isset(Tag::COLORS[$filters['tag']]), fn ($q) => $q->taggedBy($user, $filters['tag']))
            ->when(isset(OutsourceRenewal::FOLLOW_UPS[$filters['followUp']]), fn ($q) => $q->followUp($filters['followUp']))
            // Waiting for you: to tick Processed on the renewal, or to mark one of its payment requests paid
            ->when($filters['waiting'], fn ($q) => $q->where(fn ($q) => $q->waitingFor($user)
                ->orWhereIn('outsource_renewals.id', PaymentRequest::toPayBy($user)->select('outsource_renewal_id'))))
            ->orderBy($column, $direction)
            ->orderByDesc('outsource_renewals.id');
    }

    public static function relations(array $columns): array
    {
        return array_intersect(['stage', 'ceo_approved_at'], $columns) !== [] ? ['approvalRequest.steps'] : [];
    }

    /** With the workers on hold and the first permit to end, as on the page. */
    public static function load(iterable $ids, array $columns): Collection
    {
        return self::withFigures(OutsourceRenewal::with(static::relations($columns)))
            ->findMany(collect($ids)->all())->keyBy('id')->toBase();
    }

    /** @param  OutsourceRenewal  $record */
    public static function first(Model $record): string
    {
        return $record->workorder_no;
    }

    /** @param  OutsourceRenewal  $renewal */
    public static function value(Model $renewal, string $column, string $dateFormat = 'Y-m-d'): string|int|null
    {
        $approval = $column === 'ceo_approved_at' ? $renewal->approvalRequest : null;

        return match ($column) {
            'batch' => $renewal->batchLabel($dateFormat),
            'nationality' => $renewal->nationality,
            'workers_count' => $renewal->workers_count,
            'renewed_count' => $renewal->renewed_count,
            'permits_end_on' => self::permitsEndOn($renewal)?->format($dateFormat),
            'stage' => $renewal->stageLabel().($renewal->held_count ? " · {$renewal->held_count} on hold" : ''),
            'person_in_charge' => $renewal->person_in_charge,
            'created_by' => $renewal->created_by,
            'ceo_approved_at' => $approval?->status === 'approved' ? $approval->decided_at?->format($dateFormat) : null,
            'submitted_at', 'completed_at' => $renewal->{$column}?->format($dateFormat),
            'days_open' => $renewal->hasEnded() ? null : (int) $renewal->submitted_at->diffInDays(today()),
            default => null,
        };
    }

    /** The first of the renewal's workers' permits to end (withFigures), or null. */
    public static function permitsEndOn(OutsourceRenewal $renewal): ?Carbon
    {
        return $renewal->permits_end_on ? Carbon::parse($renewal->permits_end_on) : null;
    }

    /** Each renewal's workers on hold, and the first of its workers' permits to end. */
    private static function withFigures(Builder $query): Builder
    {
        return $query
            ->withCount(['workers as held_count' => fn ($w) => $w->where('stage', 'approved')->whereNotNull('hold_reason')])
            ->withMin('workers as permits_end_on', 'permit_expires_at');
    }
}
