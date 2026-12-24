<?php

namespace App\Livewire\Concerns;

use Illuminate\Database\Eloquent\Model;

/**
 * A VDR batch's worker list (ListsRecordWorkers): the Workers tab of the batch (Show, FullPage) and the list of its
 * workers opened in its own browser tab (Workers). Arrival sorts those not arrived yet first, then those arrived,
 * then PTM.
 */
trait ListsVdrBatchWorkers
{
    use ListsRecordWorkers;

    protected static function workerSorts(): array
    {
        return ['passport_no', 'biodata_type', 'recruiter', 'fwcms_ref', 'quota_approval_no', 'cv_receipt_no', 'entry_date', 'arrival'];
    }

    protected function workerSortKey(Model $worker, string $column): int|string
    {
        return match ($column) {
            'recruiter' => mb_strtolower((string) $worker->recruiter?->name),
            'entry_date' => (string) $worker->entry_date?->format('Y-m-d'),
            'arrival' => $worker->is_ptm ? 2 : ($worker->entry_date ? 1 : 0),
            default => (string) $worker->{$column},
        };
    }

    /** Name, passport no., recruiter, FWCMS ref., quota approval no. or CV receipt. */
    protected function workerSearchValues(Model $worker): array
    {
        return [$worker->name, $worker->passport_no, $worker->recruiter?->name, $worker->fwcms_ref, $worker->quota_approval_no, $worker->cv_receipt_no];
    }

    protected function workerCsvColumns(): array
    {
        return [
            'Worker' => fn (Model $worker) => $worker->name,
            'Passport no.' => fn (Model $worker) => $worker->passport_no,
            'Biodata' => fn (Model $worker) => $worker->biodataTypeLabel(),
            'Recruiter' => fn (Model $worker) => $worker->recruiter?->name,
            'FWCMS ref.' => fn (Model $worker) => $worker->fwcms_ref,
            'Quota approval no.' => fn (Model $worker) => $worker->quota_approval_no,
            'CV receipt' => fn (Model $worker) => $worker->cv_receipt_no,
            'Entry date' => fn (Model $worker) => $worker->entry_date?->format('Y-m-d'),
            'Arrival' => fn (Model $worker) => $worker->is_ptm ? 'PTM' : ($worker->entry_date ? 'Arrived' : null),
        ];
    }

    protected function workerRecord(): Model
    {
        return $this->batch;
    }

    protected function workerRelations(): array
    {
        return ['workorder.contractor', 'workers.labourWorker', 'workers.recruiter'];
    }

    protected function workerListName(): string
    {
        return 'VDR batch';
    }
}
