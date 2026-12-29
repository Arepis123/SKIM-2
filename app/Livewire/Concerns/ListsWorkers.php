<?php

namespace App\Livewire\Concerns;

use App\Models\ActivityLog;
use App\Models\Worker;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Livewire\Attributes\Computed;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A contractor's worker list with search, sorting, pagination and CSV export.
 * Shared by the Workers tab and the full-page worker list. The component needs a public
 * `$contractor` and the WithPagination trait; it may override WORKERS_PER_PAGE.
 */
trait ListsWorkers
{
    /** Search (name, passport no. or permit no.). */
    public string $workerSearch = '';

    /** Sort column (a workerSorts() key) and direction. */
    public string $workerSort = 'name';

    public string $workerSortDirection = 'asc';

    /** Sortable columns => database column. "Year in Malaysia" sorts by entry date, reversed. */
    protected static function workerSorts(): array
    {
        return [
            'passport_no' => 'passport_no',
            'name' => 'name',
            'nationality' => 'nationality',
            'entered_at' => 'entered_at',
            'permit_expires_at' => 'permit_expires_at',
            'passport_expires_at' => 'passport_expires_at',
            'status' => 'status',
            'substatus' => 'substatus',
            'type' => 'type',
            'years' => 'entered_at',
        ];
    }

    protected function workersPerPage(): int
    {
        return 15;
    }

    /** A new search starts again from page 1. */
    public function updatedWorkerSearch(): void
    {
        $this->resetPage('workersPage');
    }

    /** Click a column: sort by it ascending, or flip the direction if it's already sorted. */
    public function sortWorkers(string $column): void
    {
        if (! array_key_exists($column, static::workerSorts())) {
            return;
        }

        $this->resetPage('workersPage');

        if ($this->workerSort === $column) {
            $this->workerSortDirection = $this->workerSortDirection === 'asc' ? 'desc' : 'asc';
        } else {
            $this->workerSort = $column;
            $this->workerSortDirection = 'asc';
        }
    }

    /** Every worker on record with CLAB, active or not, searched and sorted (no paging). */
    protected function workersQuery(): HasMany|Builder
    {
        $search = trim($this->workerSearch);
        $sorts = static::workerSorts();
        $sort = array_key_exists($this->workerSort, $sorts) ? $this->workerSort : 'name';
        $direction = $this->workerSortDirection === 'desc' ? 'desc' : 'asc';

        // Fewest years in Malaysia first means the latest entry date first.
        if ($sort === 'years') {
            $direction = $direction === 'asc' ? 'desc' : 'asc';
        }

        return $this->contractor->workerRecords()
            ->when($search !== '', fn ($query) => $query->where(fn ($q) => $q
                ->where('name', 'like', "%{$search}%")
                ->orWhere('passport_no', 'like', "%{$search}%")
                ->orWhere('permit_no', 'like', "%{$search}%")))
            ->reorder($sorts[$sort], $direction)
            ->orderBy('name');
    }

    /** One page of workers (?workersPage=2). */
    #[Computed]
    public function workers()
    {
        return $this->workersQuery()->paginate($this->workersPerPage(), pageName: 'workersPage');
    }

    /** Download every matching worker (all pages) as CSV, in the current sort order; logged with the search. */
    public function exportWorkers(): StreamedResponse
    {
        $workers = $this->workersQuery()->get();
        $file = $this->contractor->clab_id.'-workers-'.today()->format('Y-m-d').'.csv';
        $search = trim($this->workerSearch);
        ActivityLog::recordAction('exported', "Contractor's workers: {$workers->count()} ".str('worker')->plural($workers->count()).' (CSV)'.($search !== '' ? ", search “{$search}”" : ''), $this->contractor);

        return response()->streamDownload(function () use ($workers) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // so Excel opens it as UTF-8
            fputcsv($out, ['Passport no.', 'Permit no.', 'Worker', 'Nationality', 'Date entry', 'Permit expires', 'Passport expiry', 'Status', 'Substatus', 'Type', 'Year in Malaysia']);

            foreach ($workers as $w) {
                /** @var Worker $w */
                fputcsv($out, [
                    $w->passport_no,
                    $w->permit_no,
                    $w->name,
                    $w->nationality,
                    $w->entered_at?->format('Y-m-d'),
                    $w->permit_expires_at?->format('Y-m-d'),
                    $w->passport_expires_at?->format('Y-m-d'),
                    $w->statusLabel(),
                    $w->substatusLabel(),
                    $w->typeLabel(),
                    $w->yearsInMalaysia(),
                ]);
            }

            fclose($out);
        }, $file, ['Content-Type' => 'text/csv']);
    }
}
