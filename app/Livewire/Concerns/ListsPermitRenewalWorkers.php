<?php

namespace App\Livewire\Concerns;

use App\Models\PermitRenewal;
use App\Models\PermitRenewalWorker;
use App\Models\SpecialPass;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;

/**
 * A PLKS renewal's worker list (ListsRecordWorkers): the Workers tab of the renewal (Show) and the full-page list
 * opened in its own browser tab (Workers), each worker with their Special Pass. Progress sorts by stage, those on hold
 * after the others still to submit; JIM result in the order of PermitRenewalWorker::OUTCOMES, those without one first.
 */
trait ListsPermitRenewalWorkers
{
    use ListsRecordWorkers;

    /**
     * Each worker's Special Pass, by renewal worker ID: the one pending or in force (linked, or found on the worker's
     * record), or else the one linked, whatever became of it.
     *
     * @return Collection<int, SpecialPass>
     */
    #[Computed]
    public function specialPasses(): Collection
    {
        $this->renewal->loadMissing('workers.specialPass.application');
        $open = SpecialPass::openFor($this->renewal->workers->pluck('worker_id'));

        return $this->renewal->workers
            ->mapWithKeys(fn (PermitRenewalWorker $worker) => [$worker->id => $worker->hasOpenSpecialPass() ? $worker->specialPass : ($open->get($worker->worker_id) ?? $worker->specialPass)])
            ->filter();
    }

    protected static function workerSorts(): array
    {
        return ['progress', 'outcome', 'passport_no', 'new_passport_no', 'date_of_birth', 'nationality', 'next_of_kin_name', 'permit_expires_at',
            'new_permit_expires_at', 'renewal_year'];
    }

    protected function workerSortKey(Model $worker, string $column): int|string
    {
        return match ($column) {
            'progress' => $worker->stage === null ? -1 : (array_flip(PermitRenewal::WORKER_STAGES)[$worker->stage] ?? 98) * 2 + ($worker->isOnHold() ? 1 : 0),
            'outcome' => $worker->outcome === null ? -1 : array_flip(array_keys(PermitRenewalWorker::OUTCOMES))[$worker->outcome] ?? 98,
            'date_of_birth', 'permit_expires_at', 'new_permit_expires_at' => (string) $worker->{$column}?->format('Y-m-d'),
            'renewal_year' => (int) $worker->renewal_year,
            'nationality', 'next_of_kin_name' => mb_strtolower((string) $worker->{$column}),
            default => (string) $worker->{$column},
        };
    }

    /** Name, passport no. (or the new one), nationality or next of kin. */
    protected function workerSearchValues(Model $worker): array
    {
        return [$worker->name, $worker->passport_no, $worker->new_passport_no, $worker->nationality, $worker->next_of_kin_name];
    }

    protected function workerCsvColumns(): array
    {
        $passes = $this->specialPasses;

        return [
            'Worker' => fn (Model $worker) => $worker->name,
            'Special Pass' => fn (Model $worker) => $passes->get($worker->id)?->statusLabel(),
            'Progress' => fn (Model $worker) => $worker->progressLabel(),
            'Progress detail' => fn (Model $worker) => $worker->progressDetail(),
            'JIM result' => fn (Model $worker) => $worker->outcomeLabel(),
            'JIM note' => fn (Model $worker) => $worker->outcome_note,
            'Passport no.' => fn (Model $worker) => $worker->passport_no,
            'New passport no.' => fn (Model $worker) => $worker->new_passport_no,
            'New passport expiry' => fn (Model $worker) => $worker->new_passport_expires_at?->format('Y-m-d'),
            'Date of birth' => fn (Model $worker) => $worker->date_of_birth?->format('Y-m-d'),
            'Nationality' => fn (Model $worker) => $worker->nationality,
            'Next of kin' => fn (Model $worker) => $worker->next_of_kin_name,
            'Relationship' => fn (Model $worker) => $worker->next_of_kin_relationship,
            'Last permit date' => fn (Model $worker) => $worker->permit_expires_at?->format('Y-m-d'),
            'New permit date' => fn (Model $worker) => $worker->new_permit_expires_at?->format('Y-m-d'),
            'Year of renewal' => fn (Model $worker) => $worker->renewal_year,
        ];
    }

    protected function workerRecord(): Model
    {
        return $this->renewal;
    }

    protected function workerRelations(): array
    {
        return ['contractor', 'workers.labourWorker', 'workers.specialPass.application'];
    }

    protected function workerListName(): string
    {
        return 'PLKS renewal';
    }
}
