<?php

namespace App\Livewire\Concerns;

use App\Models\VdrBatchWorker;
use Illuminate\Database\Eloquent\Model;

/**
 * A VDR batch's worker list (ListsRecordWorkers): the Workers tab of the batch (Show, FullPage) and the list of its
 * workers opened in its own browser tab (Workers). Status sorts those furthest behind first, then those done, those with
 * no PLKS or green card to come, then PTM.
 */
trait ListsVdrBatchWorkers
{
    use ListsRecordWorkers;

    protected static function workerSorts(): array
    {
        return ['passport_no', 'biodata_type', 'recruiter', 'fwcms_ref', 'quota_approval_no', 'cv_receipt_no', 'cv_printed_at', 'evisa', 'entry_date', 'handed_over_at',
            'jim_submitted_at', 'plks_printed_at', 'green_card_processed_at', 'green_card_received_at', 'proforma_invoice', 'standing'];
    }

    protected function workerSortKey(Model $worker, string $column): int|string
    {
        return match ($column) {
            'recruiter' => mb_strtolower((string) $worker->recruiter?->name),
            'entry_date', 'cv_printed_at', 'handed_over_at', 'jim_submitted_at', 'plks_printed_at', 'green_card_processed_at', 'green_card_received_at' => (string) $worker->{$column}?->format('Y-m-d'),
            // Not submitted, submitted, then printed, each by date
            'evisa' => $worker->evisa_printed_at ? '2'.$worker->evisa_printed_at->format('Y-m-d') : ($worker->evisa_submitted_at ? '1'.$worker->evisa_submitted_at->format('Y-m-d') : ''),
            'standing' => match (true) {
                $worker->is_ptm => 9,
                $worker->no_plks_at !== null, $worker->no_green_card_at !== null => 8,
                ($at = $worker->stage()) === null => 7,
                default => (int) array_search($at, VdrBatchWorker::STAGES, true),
            },
            default => (string) $worker->{$column},
        };
    }

    /** Name, passport no., recruiter, FWCMS ref., quota approval no., CV receipt or proforma invoice. */
    protected function workerSearchValues(Model $worker): array
    {
        return [$worker->name, $worker->passport_no, $worker->recruiter?->name, $worker->fwcms_ref, $worker->quota_approval_no, $worker->cv_receipt_no, $worker->proforma_invoice];
    }

    protected function workerCsvColumns(): array
    {
        return [
            'Worker' => fn (Model $worker) => $worker->name,
            'Passport no.' => fn (Model $worker) => $worker->passport_no,
            'Biodata type' => fn (Model $worker) => $worker->biodataTypeLabel(),
            'Recruiter' => fn (Model $worker) => $worker->recruiter?->name,
            'FWCMS ref.' => fn (Model $worker) => $worker->fwcms_ref,
            'Quota approval no.' => fn (Model $worker) => $worker->quota_approval_no,
            'CV receipt' => fn (Model $worker) => $worker->cv_receipt_no,
            'CV printed' => fn (Model $worker) => $worker->cv_printed_at?->format('Y-m-d'),
            'eVisa submitted' => fn (Model $worker) => $worker->evisa_submitted_at?->format('Y-m-d'),
            'eVisa printed' => fn (Model $worker) => $worker->evisa_printed_at?->format('Y-m-d'),
            'Entry date' => fn (Model $worker) => $worker->entry_date?->format('Y-m-d'),
            'Handed over' => fn (Model $worker) => $worker->handed_over_at?->format('Y-m-d'),
            'Submitted to JIM' => fn (Model $worker) => $worker->jim_submitted_at?->format('Y-m-d'),
            'PLKS paid' => fn (Model $worker) => $worker->plks_paid_at?->format('Y-m-d'),
            'Received from JIM' => fn (Model $worker) => $worker->plks_printed_at?->format('Y-m-d'),
            'No PLKS since' => fn (Model $worker) => $worker->no_plks_at?->format('Y-m-d'),
            'No PLKS reason' => fn (Model $worker) => $worker->no_plks_reason,
            'Green card processed' => fn (Model $worker) => $worker->green_card_processed_at?->format('Y-m-d'),
            'Green card received' => fn (Model $worker) => $worker->green_card_received_at?->format('Y-m-d'),
            'Proforma invoice' => fn (Model $worker) => $worker->proforma_invoice,
            'Green card paid by' => fn (Model $worker) => $worker->green_card_processed_at === null ? null : ($worker->green_card_by_employer ? 'Employer' : 'CLAB'),
            'No green card since' => fn (Model $worker) => $worker->no_green_card_at?->format('Y-m-d'),
            'No green card reason' => fn (Model $worker) => $worker->no_green_card_reason,
            'Status' => fn (Model $worker) => $worker->standing($this->batch)['label'] ?? null,
        ];
    }

    protected function workerRecord(): Model
    {
        return $this->batch;
    }

    protected function workerRelations(): array
    {
        return ['workorder.contractor', 'workers.labourWorker', 'workers.recruiter', 'workers.paymentRequests'];
    }

    protected function workerListName(): string
    {
        return 'VDR batch';
    }
}
