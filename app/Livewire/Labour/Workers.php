<?php

namespace App\Livewire\Labour;

use App\Livewire\Concerns\SavesViews;
use App\Models\ActivityLog;
use App\Models\Contractor;
use App\Models\Worker;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Labour > All labours: every foreign worker on record with CLAB, across all contractors. */
#[Layout('layouts.app')]
#[Title('All labours')]
class Workers extends Component
{
    use SavesViews;
    use WithPagination;

    /** Columns users may sort by => database column ("contractor" sorts by company name). */
    private const SORTABLE = [
        'passport_no' => 'workers.passport_no', 'permit_no' => 'workers.permit_no', 'name' => 'workers.name', 'contractor' => 'contractors.name',
        'nationality' => 'workers.nationality', 'type' => 'workers.type', 'status' => 'workers.status',
        'substatus' => 'workers.substatus', 'entered_at' => 'workers.entered_at',
        'permit_expires_at' => 'workers.permit_expires_at', 'passport_expires_at' => 'workers.passport_expires_at',
    ];

    /** Filters in the "Filters" popover (counted on its badge). */
    private const ADVANCED_FILTERS = ['substatus', 'type', 'nationality', 'passport', 'limit', 'expiring', 'reportDue', 'added', 'clab'];

    private const FILTERS = ['search', 'status', 'substatus', 'type', 'nationality', 'passport', 'limit', 'expiring', 'reportDue', 'added', 'clab'];

    /** Workers loaded at a time while writing the CSV export. */
    private const EXPORT_CHUNK = 500;

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $status = '';

    #[Url(except: '')]
    public string $substatus = '';

    #[Url(except: '')]
    public string $type = '';

    #[Url(except: '')]
    public string $nationality = '';

    /** A Worker::PASSPORT_EXPIRY band (the Labour dashboard links here). */
    #[Url(except: '')]
    public string $passport = '';

    /** A Worker::WORK_LIMIT tone: past the 13-year limit, or reaching it within 12 months. */
    #[Url(except: '')]
    public string $limit = '';

    #[Url(except: false)]
    public bool $expiring = false;

    /** Still active two months after the permit expired: CLAB lodges a police report for them (export the list for it). */
    #[Url(as: 'report_due', except: false)]
    public bool $reportDue = false;

    /** Only workers CLAB holds (returned, waiting for a new contractor). */
    #[Url(except: false)]
    public bool $clab = false;

    /** Only records added since the first of this month (the Labour dashboard links here). */
    #[Url(except: false)]
    public bool $added = false;

    #[Url(except: 'name')]
    public string $sortBy = 'name';

    #[Url(except: 'asc')]
    public string $sortDirection = 'asc';

    public function updated(string $property): void
    {
        if (in_array($property, self::FILTERS, true)) {
            $this->resetPage();
        }
    }

    public function sort(string $column): void
    {
        if (! array_key_exists($column, self::SORTABLE)) {
            return;
        }

        if ($this->sortBy === $column) {
            $this->sortDirection = $this->sortDirection === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sortBy = $column;
            $this->sortDirection = 'asc';
        }

        $this->resetPage();
    }

    public function removeFilter(string $filter): void
    {
        if (in_array($filter, self::FILTERS, true)) {
            $this->reset($filter);
            $this->resetPage();
        }
    }

    public function clearFilters(): void
    {
        $this->reset(...self::FILTERS);
        $this->resetPage();
    }

    /** @return list<string> */
    protected function savedViewFields(): array
    {
        return self::FILTERS;
    }

    public function hasFilters(): bool
    {
        return $this->search !== '' || $this->status !== '' || $this->advancedFilterCount() > 0;
    }

    public function advancedFilterCount(): int
    {
        return collect(self::ADVANCED_FILTERS)->filter(fn ($f) => (bool) $this->{$f})->count();
    }

    /** Chips shown under the filter bar: filter => label. */
    public function activeChips(): array
    {
        return array_filter([
            'status' => isset(Worker::STATUSES[$this->status]) ? 'Status: '.Worker::STATUSES[$this->status]['label'] : null,
            'substatus' => $this->substatus !== '' ? 'Substatus: '.$this->substatus : null,
            'type' => isset(Worker::TYPES[$this->type]) ? 'Type: '.Worker::TYPES[$this->type] : null,
            'nationality' => $this->nationality !== '' ? 'Nationality: '.$this->nationality : null,
            'passport' => isset(Worker::PASSPORT_EXPIRY[$this->passport]) ? 'Passport expires: '.Worker::PASSPORT_EXPIRY[$this->passport]['label'] : null,
            'limit' => isset(Worker::WORK_LIMIT[$this->limit]) ? '13-year limit: '.Worker::WORK_LIMIT[$this->limit]['label'] : null,
            'expiring' => $this->expiring ? 'Permit or passport expiring within 60 days' : null,
            'reportDue' => $this->reportDue ? 'Police report due' : null,
            'added' => $this->added ? 'Added this month' : null,
            'clab' => $this->clab ? 'Held by CLAB' : null,
        ]);
    }

    /**
     * Searched, filtered and sorted workers (no paging), joined to their contractor. It selects nothing: callers
     * take the ids, because sorting tens of thousands of whole rows (by contractor name, say) is slow.
     */
    private function query(): Builder
    {
        $column = self::SORTABLE[$this->sortBy] ?? 'workers.name';
        $direction = $this->sortDirection === 'desc' ? 'desc' : 'asc';
        $term = '%'.trim($this->search).'%';

        return Worker::query()
            ->join('contractors', 'contractors.id', '=', 'workers.contractor_id')
            ->when(trim($this->search) !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('workers.name', 'like', $term)
                ->orWhere('workers.passport_no', 'like', $term)
                ->orWhere('workers.permit_no', 'like', $term)
                ->orWhere('contractors.name', 'like', $term)
                ->orWhere('contractors.clab_id', 'like', $term)))
            ->when(array_key_exists($this->status, Worker::STATUSES), fn ($q) => $q->where('workers.status', $this->status))
            ->when($this->substatus !== '', fn ($q) => $q->where('workers.substatus', $this->substatus))
            ->when(array_key_exists($this->type, Worker::TYPES), fn ($q) => $q->where('workers.type', $this->type))
            ->when($this->nationality !== '', fn ($q) => $q->where('workers.nationality', $this->nationality))
            ->when(isset(Worker::PASSPORT_EXPIRY[$this->passport]), fn ($q) => $q->passportExpiry($this->passport))
            ->when($this->expiring, fn ($q) => $q->expiringSoon())
            ->when($this->added, fn ($q) => $q->addedInMonth(today()))
            ->when(isset(Worker::WORK_LIMIT[$this->limit]), fn ($q) => $q->workLimit($this->limit))
            ->when($this->clab, fn ($q) => $q->where('contractors.clab_id', Contractor::CLAB_ID))
            ->when($this->reportDue, fn ($q) => $q->policeReportDue())
            ->orderBy($column, $direction)
            ->orderBy('workers.name');
    }

    /** One page of workers: the page's ids are found first, then only those workers are loaded. */
    #[Computed]
    public function workers(): LengthAwarePaginator
    {
        $page = $this->query()->paginate(10, ['workers.id']);
        $workers = Worker::with('contractor')->findMany($page->pluck('id'))->keyBy('id');

        return $page->through(fn (Worker $row) => $workers[$row->id]);
    }

    #[Computed]
    public function statusCounts(): array
    {
        return Worker::query()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status')->all();
    }

    #[Computed]
    public function nationalities(): array
    {
        return Worker::query()->distinct()->orderBy('nationality')->pluck('nationality')->all();
    }

    /**
     * Download every matching worker (all pages) as CSV, in the current sort order. The workers are loaded a chunk
     * at a time as the file is written: every worker on record at once would not fit in memory.
     */
    public function export(): StreamedResponse
    {
        $ids = $this->query()->pluck('workers.id');
        ActivityLog::recordDownload('exported', "Workers list: {$ids->count()} ".str('worker')->plural($ids->count()).' (CSV)', module: 'labour');

        return response()->streamDownload(function () use ($ids) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // so Excel opens it as UTF-8
            fputcsv($out, ['Passport no.', 'Permit no.', 'Worker', 'CLAB ID', 'Contractor', 'Nationality', 'Type', 'Status', 'Substatus', 'Date entry', 'Permit expires', 'Passport expiry'], escape: '');
            foreach ($ids->chunk(self::EXPORT_CHUNK) as $chunk) {
                $workers = Worker::with('contractor')->findMany($chunk)->keyBy('id');
                foreach ($chunk as $id) {
                    $w = $workers[$id];
                    fputcsv($out, [
                        $w->passport_no, $w->permit_no, $w->name, $w->contractor->clab_id, $w->contractor->name, $w->nationality, $w->typeLabel(),
                        $w->statusLabel(), $w->substatusLabel(), $w->entered_at?->format('Y-m-d'),
                        $w->permit_expires_at?->format('Y-m-d'), $w->passport_expires_at?->format('Y-m-d'),
                    ], escape: '');
                }
            }
            fclose($out);
        }, 'workers-'.today()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv']);
    }
}
