<?php

namespace App\Livewire\Concerns;

use App\Models\OutsourceRenewal;
use Illuminate\Database\Eloquent\Model;

/**
 * An outsource renewal's worker list (ListsRecordWorkers): the Workers tab of the renewal (Show) and the full-page
 * list opened in its own browser tab (Workers). Progress sorts by stage, with those not renewed or sent home last;
 * FOMEMA by status, those not registered first.
 */
trait ListsOutsourceRenewalWorkers
{
    use ListsRecordWorkers;

    protected static function workerSorts(): array
    {
        return ['progress', 'fomema', 'passport_no', 'contractor', 'permit_expires_at', 'new_permit_expires_at', 'renewal_year'];
    }

    protected function workerSortKey(Model $worker, string $column): int|string
    {
        return match ($column) {
            'progress' => $worker->outcome && $worker->outcome !== 'renewed' ? 99
                : ($worker->stage === null ? -1 : array_flip(OutsourceRenewal::WORKER_STAGES)[$worker->stage] ?? 98),
            'fomema' => $worker->fomema_status === null ? -1 : array_flip(array_keys(OutsourceRenewal::FOMEMA_STATUSES))[$worker->fomema_status] ?? 98,
            'contractor' => mb_strtolower($worker->contractorName()),
            'permit_expires_at', 'new_permit_expires_at' => (string) $worker->{$column}?->format('Y-m-d'),
            'renewal_year' => (int) $worker->renewal_year,
            default => (string) $worker->{$column},
        };
    }

    /** Name, passport no. (or the new one), permit no. or contractor. */
    protected function workerSearchValues(Model $worker): array
    {
        return [$worker->name, $worker->passport_no, $worker->new_passport_no, $worker->permit_no, $worker->contractorName()];
    }

    protected function workerCsvColumns(): array
    {
        return [
            'Worker' => fn (Model $worker) => $worker->name,
            'Passport no.' => fn (Model $worker) => $worker->passport_no,
            'New passport no.' => fn (Model $worker) => $worker->new_passport_no,
            'Date of birth' => fn (Model $worker) => $worker->date_of_birth?->format('Y-m-d'),
            'Contractor' => fn (Model $worker) => $worker->contractorName(),
            'Progress' => fn (Model $worker) => $worker->progressLabel(),
            'Progress detail' => fn (Model $worker) => $worker->progressDetail() ?? $worker->outcome_note,
            'FOMEMA' => fn (Model $worker) => $worker->fomemaLabel(),
            'FOMEMA detail' => fn (Model $worker) => $worker->fomemaDetail(),
            'Permit no.' => fn (Model $worker) => $worker->permit_no,
            'Last permit date' => fn (Model $worker) => $worker->permit_expires_at?->format('Y-m-d'),
            'New permit date' => fn (Model $worker) => $worker->new_permit_expires_at?->format('Y-m-d'),
            'Year' => fn (Model $worker) => $worker->renewal_year,
        ];
    }

    protected function workerRecord(): Model
    {
        return $this->renewal;
    }

    protected function workerRelations(): array
    {
        return ['workers.labourWorker.contractor', 'workers.contractor'];
    }

    protected function workerListName(): string
    {
        return 'Outsource renewal';
    }
}
