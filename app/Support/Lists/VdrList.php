<?php

namespace App\Support\Lists;

use App\Models\Tag;
use App\Models\User;
use App\Models\VdrBatch;
use App\Models\VdrWorkorder;
use App\Models\Worker;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/** VDR > All VDRs: every workorder, under its All, Normal and Outsource tabs, with how much of its quota is used (ListDefinition). */
class VdrList extends ListDefinition
{
    public const KEY = 'vdrs';

    public const TITLE = 'VDRs';

    public const NOUN = 'workorder';

    public const MODULE = 'vdr';

    public const ROUTE = 'vdr.workorders.index';

    public const MODEL = VdrWorkorder::class;

    public const ID = 'vdr_workorders.id';

    public const FIRST = 'Workorder no.';

    /** "workorder_no" sorts by the order they were keyed in, as the numbers run on across the months. */
    public const SORTABLE = [
        'workorder_no' => 'vdr_workorders.id', 'contractor' => 'contractors.name', 'clab_id' => 'contractors.clab_id',
        'ack_no' => 'vdr_workorders.ack_no', 'approval_no' => 'vdr_quotas.approval_no', 'approved_at' => 'vdr_quotas.approved_at',
        'expires_at' => 'vdr_quotas.expires_at', 'submitted_at' => 'vdr_workorders.submitted_at', 'created_by' => 'vdr_workorders.created_by',
    ];

    /** Type shows on the All tab only: the Normal and Outsource tabs already say it. */
    public const COLUMNS = [
        'contractor' => 'Contractor',
        'clab_id' => 'CLAB ID',
        'worker_type' => 'Type',
        'ack_no' => 'Acknowledgement no.',
        'approval_no' => 'Quota approval no.',
        'approved_at' => 'Quota approved',
        'quota_used' => 'Quota used',
        'quota_left' => 'Left',
        'expires_at' => 'Quota expiry',
        'act446' => 'Act 446 approval',
        'batches_count' => 'Batches',
        'latest_batch' => 'Latest batch',
        'submitted_at' => 'Submitted',
        'created_by' => 'Created by',
    ];

    public const DEFAULT_COLUMNS = ['contractor', 'quota_used', 'quota_left', 'expires_at', 'latest_batch', 'submitted_at'];

    public const NOTES = [
        'clab_id' => 'The contractor\'s',
        'worker_type' => 'All tab only',
        'quota_used' => 'Workers applied for, of the places approved',
        'quota_left' => 'Places still free in the quota',
        'act446' => 'For the workers\' accommodation',
    ];

    public const NUMERIC = ['quota_left', 'batches_count'];

    /**
     * Joined to the contractor and the quota approval, to search and sort by them. The search also finds a batch by its
     * no. or receipt no., and a worker in one by name, FWCMS ref., proforma invoice or the start of a passport no., theirs now in Labour too.
     *
     * @param  array{workerType: string, search: string, quota: string, stage: string, tag: string, waiting: bool, dueBack: bool, sortBy: string, sortDirection: string}  $filters
     */
    public static function query(array $filters, User $user): Builder
    {
        $column = self::SORTABLE[$filters['sortBy']] ?? 'vdr_workorders.submitted_at';
        $direction = $filters['sortDirection'] === 'asc' ? 'asc' : 'desc';
        $search = trim($filters['search']);
        $term = '%'.$search.'%';
        $passportNo = Worker::cleanPassportNo($search);

        return VdrWorkorder::query()
            ->select('vdr_workorders.*')
            ->join('contractors', 'contractors.id', '=', 'vdr_workorders.contractor_id')
            ->leftJoin('vdr_quotas', fn ($join) => $join->on('vdr_quotas.vdr_workorder_id', '=', 'vdr_workorders.id')->where('vdr_quotas.kind', 'client'))
            ->when(isset(Worker::TYPES[$filters['workerType']]), fn ($q) => $q->where('vdr_workorders.worker_type', $filters['workerType']))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('vdr_workorders.workorder_no', 'like', $term)
                ->orWhere('contractors.name', 'like', $term)
                ->orWhere('contractors.clab_id', 'like', $term)
                ->orWhere('vdr_quotas.approval_no', 'like', $term)
                ->orWhere('vdr_workorders.ack_no', 'like', $term)
                ->orWhereIn('vdr_workorders.id', VdrBatch::select('vdr_workorder_id')->where(fn ($q) => $q->where('receipt_no', 'like', $search.'%')->when(ctype_digit($search), fn ($q) => $q->orWhere('batch_no', (int) $search))))
                ->orWhereIn('vdr_workorders.id', VdrBatch::select('vdr_batches.vdr_workorder_id')->join('vdr_batch_workers', 'vdr_batch_workers.vdr_batch_id', '=', 'vdr_batches.id')
                    ->leftJoin('workers', 'workers.id', '=', 'vdr_batch_workers.worker_id')
                    ->where(fn ($q) => $q->where('vdr_batch_workers.name', 'like', $term)->orWhere('vdr_batch_workers.fwcms_ref', 'like', $search.'%')->orWhere('vdr_batch_workers.proforma_invoice', 'like', $term)
                        ->orWhere('vdr_batch_workers.passport_no', 'like', $passportNo.'%')->orWhere('workers.passport_no', 'like', $passportNo.'%')))))
            ->when(isset(VdrWorkorder::QUOTA_STATES[$filters['quota']]), fn ($q) => $q->quotaState($filters['quota']))
            ->when(isset(VdrBatch::STAGES[$filters['stage']]), fn ($q) => $q->whereHas('batches', fn ($q) => $q->atStage($filters['stage'])))
            ->when(isset(Tag::COLORS[$filters['tag']]), fn ($q) => $q->taggedBy($user, $filters['tag']))
            ->when($filters['waiting'], fn ($q) => $q->whereHas('batches', fn ($q) => $q->waitingFor($user)))
            ->when($filters['dueBack'], fn ($q) => $q->whereHas('batches', fn ($q) => $q->dueBackToClab()))
            ->orderBy($column, $direction)
            ->orderByDesc('vdr_workorders.id');
    }

    /** Without Type on a worker type tab. */
    public static function shown(array $columns, array $filters): array
    {
        return array_values(array_filter($columns, fn (string $column): bool => $column !== 'worker_type' || ! isset(Worker::TYPES[$filters['workerType'] ?? ''])));
    }

    /** The quota and Act 446 approvals give the places the workorder has; the list's rows read the latest batch. */
    public static function relations(array $columns): array
    {
        return ['contractor', 'quota', 'act446Quota', 'latestBatch.approvalRequest.steps'];
    }

    /** With the workers applied for and the batches counted. */
    public static function load(iterable $ids, array $columns): Collection
    {
        return VdrWorkorder::with(static::relations($columns))->withCount('workers', 'batches')
            ->findMany(collect($ids)->all())->keyBy('id')->toBase();
    }

    /** @param  VdrWorkorder  $record */
    public static function first(Model $record): string
    {
        return $record->workorder_no;
    }

    /** @param  VdrWorkorder  $workorder */
    public static function value(Model $workorder, string $column, string $dateFormat = 'Y-m-d'): string|int|null
    {
        $act446 = $workorder->act446Quota;
        $latest = $workorder->latestBatch;

        return match ($column) {
            'contractor' => $workorder->contractor->name,
            'clab_id' => $workorder->contractor->clab_id,
            'worker_type' => $workorder->workerTypeLabel(),
            'ack_no' => $workorder->ack_no,
            'approval_no' => $workorder->quota?->approval_no,
            'approved_at' => $workorder->quota?->approved_at?->format($dateFormat),
            'quota_used' => $workorder->quotaUsed().' / '.$workorder->quotaApproved(),
            'quota_left' => $workorder->quotaLeft(),
            'expires_at' => $workorder->quota?->expires_at?->format($dateFormat),
            'act446' => $act446 ? $act446->approval_no.' · '.$act446->approved_count.' '.str('worker')->plural($act446->approved_count).', until '.($act446->expires_at?->format($dateFormat) ?? '—') : null,
            'batches_count' => $workorder->batches_count,
            'latest_batch' => $latest ? $latest->batch_no.' · '.$latest->stageLabel() : 'No batch yet',
            'submitted_at' => $workorder->submitted_at->format($dateFormat),
            'created_by' => $workorder->created_by,
            default => null,
        };
    }
}
