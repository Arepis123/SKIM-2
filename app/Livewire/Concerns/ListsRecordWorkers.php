<?php

namespace App\Livewire\Concerns;

use App\Models\ActivityLog;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The worker list of a renewal or a VDR batch with search, sorting and CSV export, like a contractor's (ListsWorkers):
 * the Workers tab of the record and the full-page list opened in its own browser tab. Every worker is listed, so the
 * list is searched and sorted as loaded. Each kind of record says what is searched, how its columns sort and what goes
 * in the CSV (ListsPermitRenewalWorkers, ListsOutsourceRenewalWorkers, ListsVdrBatchWorkers).
 */
trait ListsRecordWorkers
{
    /** Search: see workerSearchValues(). */
    public string $workerSearch = '';

    /** Sort column ('name' or a workerSorts() value) and direction. */
    public string $workerSort = 'name';

    public string $workerSortDirection = 'asc';

    /** @return list<string> the sortable columns besides 'name' */
    abstract protected static function workerSorts(): array;

    /** What $worker is sorted by in $column, one of workerSorts(). */
    abstract protected function workerSortKey(Model $worker, string $column): int|string;

    /** @return list<?string> what the search looks in for $worker */
    abstract protected function workerSearchValues(Model $worker): array;

    /** @return array<string, Closure(Model): mixed> the CSV's columns after No.: heading => value */
    abstract protected function workerCsvColumns(): array;

    /** The renewal or batch whose workers are listed: its `workers`, and its `reference_no` in the CSV's name. */
    abstract protected function workerRecord(): Model;

    /** @return list<string> the record's relations the list shows, loaded if they aren't */
    abstract protected function workerRelations(): array;

    /** The kind of record, "PLKS renewal", "VDR batch"…: the CSV's name and the activity log's. */
    abstract protected function workerListName(): string;

    /** Click a column: sort by it ascending, or flip the direction if it's already sorted. */
    public function sortWorkers(string $column): void
    {
        if ($column !== 'name' && ! in_array($column, static::workerSorts(), true)) {
            return;
        }

        if ($this->workerSort === $column) {
            $this->workerSortDirection = $this->workerSortDirection === 'asc' ? 'desc' : 'asc';
        } else {
            $this->workerSort = $column;
            $this->workerSortDirection = 'asc';
        }
    }

    /** The record's workers matching the search, in the order chosen, then by name. */
    public function shownWorkers(): Collection
    {
        $record = $this->workerRecord()->loadMissing($this->workerRelations());
        $search = mb_strtolower(trim($this->workerSearch));
        $sort = in_array($this->workerSort, static::workerSorts(), true) ? $this->workerSort : 'name';
        $sign = $this->workerSortDirection === 'desc' ? -1 : 1;
        $key = fn (Model $worker) => $sort === 'name' ? mb_strtolower($worker->name) : $this->workerSortKey($worker, $sort);

        return $record->workers
            ->filter(fn (Model $worker) => $search === '' || collect($this->workerSearchValues($worker))
                ->contains(fn (?string $value) => $value !== null && str_contains(mb_strtolower($value), $search)))
            ->sort(fn (Model $a, Model $b) => $sign * ($key($a) <=> $key($b)) ?: strcasecmp($a->name, $b->name))
            ->values();
    }

    /** Download the workers listed (every one matching the search) as CSV, in the order shown; logged with the search. */
    public function exportWorkers(): StreamedResponse
    {
        $workers = $this->shownWorkers();
        $columns = $this->workerCsvColumns();
        $what = $this->workerListName();
        $record = $this->workerRecord();
        $file = str($what)->slug().'-'.str_replace('/', '-', $record->reference_no).'-workers-'.today()->format('Y-m-d').'.csv';
        $search = trim($this->workerSearch);
        ActivityLog::recordAction('exported', "{$what}'s workers: {$workers->count()} ".str('worker')->plural($workers->count()).' (CSV)'.($search !== '' ? ", search “{$search}”" : ''), $record);

        return response()->streamDownload(function () use ($workers, $columns) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // so Excel opens it as UTF-8
            fputcsv($out, ['No.', ...array_keys($columns)]);

            foreach ($workers as $i => $worker) {
                fputcsv($out, [$i + 1, ...array_map(fn (Closure $value) => $value($worker), array_values($columns))]);
            }

            fclose($out);
        }, $file, ['Content-Type' => 'text/csv']);
    }
}
