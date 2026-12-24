<?php

namespace App\Livewire\Concerns;

use App\Models\Worker;
use Illuminate\Database\Eloquent\Model;

/**
 * A local transfer's worker list (ListsRecordWorkers): the Workers tab of the transfer (Show) and the full-page list
 * opened in its own browser tab (Workers). Each worker is their record in Labour, so status and "Now with" are where
 * they stand today.
 */
trait ListsLocalTransferWorkers
{
    use ListsRecordWorkers;

    protected static function workerSorts(): array
    {
        return ['passport_no', 'nationality', 'permit_expires_at', 'status', 'contractor'];
    }

    protected function workerSortKey(Model $worker, string $column): int|string
    {
        return match ($column) {
            'nationality' => mb_strtolower((string) $worker->nationality),
            'permit_expires_at' => (string) $worker->permit_expires_at?->format('Y-m-d'),
            'status' => array_flip(array_keys(Worker::STATUSES))[$worker->status] ?? 98,
            'contractor' => mb_strtolower((string) $worker->contractor?->name),
            default => (string) $worker->{$column},
        };
    }

    /** Name, passport no., nationality or the contractor they're with now. */
    protected function workerSearchValues(Model $worker): array
    {
        return [$worker->name, $worker->passport_no, $worker->nationality, $worker->contractor?->name];
    }

    protected function workerCsvColumns(): array
    {
        return [
            'Worker' => fn (Model $worker) => $worker->name,
            'Passport no.' => fn (Model $worker) => $worker->passport_no,
            'Nationality' => fn (Model $worker) => $worker->nationality,
            'Permit expiry' => fn (Model $worker) => $worker->permit_expires_at?->format('Y-m-d'),
            'Status' => fn (Model $worker) => $worker->statusLabel(),
            'Now with' => fn (Model $worker) => $worker->contractor?->name,
        ];
    }

    protected function workerRecord(): Model
    {
        return $this->transfer;
    }

    protected function workerRelations(): array
    {
        return ['fromContractor', 'toContractor', 'workers.contractor'];
    }

    protected function workerListName(): string
    {
        return 'Local transfer';
    }
}
