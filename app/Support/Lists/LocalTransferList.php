<?php

namespace App\Support\Lists;

use App\Models\ApprovalRequestStep;
use App\Models\LocalTransfer;
use App\Models\Tag;
use App\Models\User;
use App\Models\Worker;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Local Transfer > All local transfers, under its All, Normal and Outsource tabs (ListDefinition). */
class LocalTransferList extends ListDefinition
{
    public const KEY = 'local-transfers';

    public const TITLE = 'Local transfers';

    public const NOUN = 'transfer';

    public const MODULE = 'local-transfer';

    public const ROUTE = 'local-transfers.index';

    public const MODEL = LocalTransfer::class;

    public const ID = 'local_transfers.id';

    public const FIRST = 'Reference';

    public const SORTABLE = [
        'reference_no' => 'local_transfers.reference_no', 'from' => 'from_contractors.name', 'to' => 'to_contractors.name',
        'from_clab_id' => 'from_contractors.clab_id', 'to_clab_id' => 'to_contractors.clab_id',
        'workers_count' => 'local_transfers.workers_count', 'submitted_at' => 'local_transfers.submitted_at', 'completed_at' => 'local_transfers.completed_at',
        'contract_starts_at' => 'local_transfers.contract_starts_at', 'contract_ends_at' => 'local_transfers.contract_ends_at',
    ];

    /** Type shows on the All tab only: the Normal and Outsource tabs already say it. */
    public const COLUMNS = [
        'from' => 'From',
        'from_clab_id' => 'From CLAB ID',
        'to' => 'To',
        'to_clab_id' => 'To CLAB ID',
        'workers_count' => 'Workers',
        'worker_type' => 'Type',
        'status' => 'Status',
        'reason' => 'Reason',
        'requested_by' => 'Requested by',
        'submitted_at' => 'Submitted',
        // Named after the two steps they were (kept: users' saved columns have these keys)
        'hou_verified_at' => 'First step approved',
        'ceo_approved_at' => 'Approved',
        'contract_starts_at' => 'Contract starts',
        'contract_ends_at' => 'Contract ends',
        'completed_at' => 'Transferred',
        'completed_by' => 'Transferred by',
        'days_open' => 'Days open',
    ];

    public const DEFAULT_COLUMNS = ['from', 'to', 'workers_count', 'worker_type', 'status', 'submitted_at', 'completed_at'];

    public const NOTES = [
        'worker_type' => 'All tab only',
        'requested_by' => 'Who asked for the transfer',
        'hou_verified_at' => 'When its first approval step was approved',
        'ceo_approved_at' => 'When its last approval step was approved',
        'contract_starts_at' => 'Outsource workers going on CLAB\'s contract',
        'contract_ends_at' => 'Outsource workers going on CLAB\'s contract',
        'days_open' => 'Since submitted, while a draft or pending approval or handover',
    ];

    public const NUMERIC = ['workers_count', 'days_open'];

    /**
     * @param  array{workerType: string, search: string, status: string, tag: string, overdue: bool, dueBack: bool, sortBy: string, sortDirection: string}  $filters
     */
    public static function query(array $filters, User $user): Builder
    {
        $column = self::SORTABLE[$filters['sortBy']] ?? 'local_transfers.submitted_at';
        $direction = $filters['sortDirection'] === 'asc' ? 'asc' : 'desc';
        $search = trim($filters['search']);
        $term = '%'.$search.'%';

        return LocalTransfer::query()
            ->select('local_transfers.*')
            // Joined only to search or sort by the contractors: counting every transfer is quicker without them.
            ->when($search !== '' || str_contains($column, '_contractors.'), fn ($q) => $q
                ->join('contractors as from_contractors', 'from_contractors.id', '=', 'local_transfers.from_contractor_id')
                ->join('contractors as to_contractors', 'to_contractors.id', '=', 'local_transfers.to_contractor_id'))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('local_transfers.reference_no', 'like', $term)
                ->orWhere('from_contractors.name', 'like', $term)
                ->orWhere('from_contractors.clab_id', 'like', $term)
                ->orWhere('to_contractors.name', 'like', $term)
                ->orWhere('to_contractors.clab_id', 'like', $term)))
            ->when(isset(LocalTransfer::STAGES[$filters['status']]), fn ($q) => $q->where('local_transfers.status', $filters['status']))
            ->when(isset(Tag::COLORS[$filters['tag']]), fn ($q) => $q->taggedBy($user, $filters['tag']))
            ->when(isset(Worker::TYPES[$filters['workerType']]), fn ($q) => $q->where('local_transfers.worker_type', $filters['workerType']))
            ->when($filters['overdue'], fn ($q) => $q->open()->whereDate('local_transfers.submitted_at', '<', today()->subDays(LocalTransfer::OVERDUE_AFTER)))
            ->when($filters['dueBack'], fn ($q) => $q->dueBackToClab())
            ->orderBy($column, $direction)
            ->orderByDesc('local_transfers.id');
    }

    /** Without Type on a worker type tab. */
    public static function shown(array $columns, array $filters): array
    {
        return array_values(array_filter($columns, fn (string $column): bool => $column !== 'worker_type' || ! isset(Worker::TYPES[$filters['workerType'] ?? ''])));
    }

    public static function relations(array $columns): array
    {
        return [
            'fromContractor', 'toContractor',
            // Status says who it waits for, or that its workers are due back; the approval dates are its steps'
            ...(array_intersect(['status', 'hou_verified_at', 'ceo_approved_at'], $columns) !== [] ? ['approvalRequest.steps'] : []),
            ...(in_array('status', $columns, true) ? ['workers.contracts', 'workers.currentEmployment'] : []),
            ...(in_array('requested_by', $columns, true) ? ['requestedBy'] : []),
        ];
    }

    /** @param  LocalTransfer  $record */
    public static function first(Model $record): string
    {
        return $record->reference_no;
    }

    /** @param  LocalTransfer  $transfer */
    public static function value(Model $transfer, string $column, string $dateFormat = 'Y-m-d'): string|int|null
    {
        return match ($column) {
            'from' => $transfer->fromContractor->name,
            'from_clab_id' => $transfer->fromContractor->clab_id,
            'to' => $transfer->toContractor->name,
            'to_clab_id' => $transfer->toContractor->clab_id,
            'workers_count' => $transfer->workers_count,
            'worker_type' => $transfer->workerTypeLabel(),
            // Outsourced workers due back to CLAB: as on the list, this replaces "Transferred"
            'status' => match ($transfer->returnTone()) {
                'overdue' => 'Overdue to CLAB',
                'soon' => 'Due back '.$transfer->contract_ends_at->format($dateFormat),
                default => $transfer->stageLabel(),
            },
            'reason' => $transfer->reason,
            'requested_by' => $transfer->requested_by_name ?? $transfer->requestedBy?->name,
            'hou_verified_at' => $transfer->approvalRequest?->steps->filter(fn (ApprovalRequestStep $step) => $step->sort === 1 && $step->outcome === 'approved')->first()?->decided_at?->format($dateFormat),
            'ceo_approved_at' => $transfer->approvalRequest?->status === 'approved' ? $transfer->approvalRequest->decided_at?->format($dateFormat) : null,
            'submitted_at', 'contract_starts_at', 'contract_ends_at', 'completed_at' => $transfer->{$column}?->format($dateFormat),
            'completed_by' => $transfer->completed_by,
            'days_open' => $transfer->isOpen() ? (int) $transfer->submitted_at->diffInDays(today()) : null,
            default => null,
        };
    }
}
