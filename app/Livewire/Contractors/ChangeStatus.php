<?php

namespace App\Livewire\Contractors;

use App\Livewire\Concerns\ViewOnlyInModule;
use App\Models\ActivityLog;
use App\Models\Contractor;
use App\Models\StatusChange;
use App\Support\SpreadsheetReader;
use Flux\Flux;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Contractor > Change Status: change the status of many contractors at once. It opens on New Change; its other tab,
 * History, has every contractor's status changes, whoever made them, newest first, and is all view-only users see.
 * Step 1 picks the changes, one of two ways (tick contractors, or import a CSV/Excel file).
 * Step 2 reviews every row, and only rows without a problem are applied.
 */
#[Layout('layouts.app')]
class ChangeStatus extends Component implements ViewOnlyInModule
{
    use WithFileUploads;
    use WithPagination;

    public const MAX_ROWS = 500;

    private const TABS = ['change', 'history'];

    private const MODES = ['select', 'import'];

    /** History's sortable columns => what each sorts by. */
    private const HISTORY_SORTS = [
        'date' => 'contractor_status_changes.changed_at',
        'clab_id' => 'contractors.clab_id',
        'company' => 'contractors.name',
        'from' => 'contractor_status_changes.from_status',
        'to' => 'contractor_status_changes.to_status',
        'reason' => 'contractor_status_changes.reason',
        'changed_by' => 'contractor_status_changes.changed_by',
    ];

    /** The tab: "New Change" or "History". */
    #[Url(except: 'change')]
    public string $tab = 'change';

    /** New Change, how the contractors are chosen: "Select from list" or "Import a file". */
    #[Url(except: 'select')]
    public string $mode = 'select';

    /** "Select from list" */
    public string $search = '';

    public string $statusFilter = '';

    /** @var list<int> */
    public array $selected = [];

    public string $newStatus = '';

    public string $reason = '';

    /** "Import a file" */
    public $file;

    /**
     * Review rows: clab_id, name, contractor_id, current, to, reason, problem, result.
     * result is null before applying, then 'changed' or 'skipped'.
     *
     * @var list<array<string, mixed>>
     */
    public array $rows = [];

    public bool $applied = false;

    /** "History" */
    public string $historySearch = '';

    public string $historyStatus = '';

    public string $historySortBy = 'date';

    public string $historySortDirection = 'desc';

    public function viewOnlyModule(): string
    {
        return 'contractor';
    }

    public function viewOnlyActions(): array
    {
        return ['sortHistory', 'clearHistoryFilters', 'gotoPage', 'nextPage', 'previousPage', 'setPage'];
    }

    public function viewOnlyProperties(): array
    {
        return ['historySearch', 'historyStatus'];
    }

    /** "Change status" on Contractor details > Status arrives with ?contractor=ID ticked. */
    public function mount(): void
    {
        $this->tab = in_array($this->tab, self::TABS, true) ? $this->tab : 'change';
        $this->mode = in_array($this->mode, self::MODES, true) ? $this->mode : 'select';

        // View only: History alone
        if (! auth()->user()->canEdit($this->viewOnlyModule())) {
            $this->tab = 'history';

            return;
        }

        if (($id = (int) request()->query('contractor')) && ($contractor = Contractor::find($id))) {
            $this->tab = 'change';
            $this->mode = 'select';
            $this->selected = [$contractor->id];
            $this->search = $contractor->clab_id;
        }
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedStatusFilter(): void
    {
        $this->resetPage();
    }

    public function updatedHistorySearch(): void
    {
        $this->resetPage('historyPage');
    }

    public function updatedHistoryStatus(): void
    {
        $this->resetPage('historyPage');
    }

    public function clearHistoryFilters(): void
    {
        $this->reset('historySearch', 'historyStatus');
        $this->resetPage('historyPage');
    }

    /** Sort History by $column (a HISTORY_SORTS key): again to reverse it. */
    public function sortHistory(string $column): void
    {
        if (! array_key_exists($column, self::HISTORY_SORTS)) {
            return;
        }

        if ($this->historySortBy === $column) {
            $this->historySortDirection = $this->historySortDirection === 'asc' ? 'desc' : 'asc';
        } else {
            $this->historySortBy = $column;
            $this->historySortDirection = 'asc';
        }

        $this->resetPage('historyPage');
    }

    /**
     * Every contractor's status changes, newest first unless sorted otherwise: by CLAB ID, company, reason or who
     * made it, and the status it went to.
     */
    #[Computed]
    public function history(): LengthAwarePaginator
    {
        $term = trim($this->historySearch);
        $like = '%'.$term.'%';
        $column = self::HISTORY_SORTS[$this->historySortBy] ?? self::HISTORY_SORTS['date'];

        return StatusChange::query()
            ->select('contractor_status_changes.*')
            ->leftJoin('contractors', 'contractors.id', '=', 'contractor_status_changes.contractor_id')
            ->with('contractor:id,clab_id,name')
            ->when($term !== '', fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->where('contractor_status_changes.reason', 'like', $like)
                ->orWhere('contractor_status_changes.changed_by', 'like', $like)
                ->orWhere('contractors.clab_id', 'like', $like)
                ->orWhere('contractors.name', 'like', $like)))
            ->when(isset(Contractor::STATUSES[$this->historyStatus]), fn (Builder $q) => $q->where('contractor_status_changes.to_status', $this->historyStatus))
            ->orderBy($column, $this->historySortDirection === 'asc' ? 'asc' : 'desc')
            ->orderByDesc('contractor_status_changes.changed_at')
            ->orderByDesc('contractor_status_changes.id')
            ->paginate(15, pageName: 'historyPage');
    }

    #[Computed]
    public function contractors()
    {
        $term = trim($this->search);

        return Contractor::query()
            ->withCount(['workerRecords as expired_permits_count' => fn ($q) => $q
                ->where('status', 'active')->whereDate('permit_expires_at', '<', today())])
            ->when($term !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('clab_id', 'like', "%{$term}%")
                ->orWhere('name', 'like', "%{$term}%")))
            ->when($this->statusFilter !== '', fn ($q) => $q->where('status', $this->statusFilter))
            ->orderBy('name')
            ->paginate(10);
    }

    public function toggle(int $id): void
    {
        $this->selected = in_array($id, $this->selected, true)
            ? array_values(array_diff($this->selected, [$id]))
            : [...$this->selected, $id];
    }

    /** Tick or untick every contractor on the current page. */
    public function togglePage(): void
    {
        $ids = $this->contractors->pluck('id')->all();

        $this->selected = array_diff($ids, $this->selected)
            ? array_values(array_unique([...$this->selected, ...$ids]))
            : array_values(array_diff($this->selected, $ids));
    }

    public function clearSelection(): void
    {
        $this->selected = [];
    }

    public function reviewSelection(): void
    {
        $this->validate([
            'selected' => ['required', 'array', 'max:'.self::MAX_ROWS],
            'newStatus' => ['required', 'in:'.implode(',', array_keys(Contractor::STATUSES))],
            'reason' => ['required', 'string', 'max:500'],
        ], [
            'selected.required' => 'Tick at least one contractor.',
        ], ['newStatus' => 'new status']);

        $this->rows = Contractor::whereIn('id', $this->selected)->orderBy('name')->get()
            ->map(fn (Contractor $c) => $this->row($c->clab_id, $c->name, $c, $this->newStatus, $this->reason))
            ->all();
    }

    public function reviewImport(): void
    {
        $this->validate([
            'file' => ['required', 'file', 'max:2048', 'mimes:csv,txt,xlsx'],
        ], [
            'file.mimes' => 'Upload a CSV or Excel (.xlsx) file.',
        ]);

        try {
            $lines = SpreadsheetReader::rows($this->file->getRealPath(), $this->file->getClientOriginalExtension());
        } catch (RuntimeException $e) {
            $this->addError('file', $e->getMessage());

            return;
        }

        $lines = array_values(array_filter($lines, fn ($line) => implode('', $line) !== ''));
        $columns = $this->columns($lines[0] ?? []);

        if ($missing = array_diff(['clab_id', 'name', 'status', 'reason'], array_keys($columns))) {
            $labels = ['clab_id' => 'CLAB ID', 'name' => 'Company name', 'status' => 'Status', 'reason' => 'Reason'];
            $this->addError('file', 'The first row must have the column headings CLAB ID, Company name, Status and Reason. Missing: '
                .implode(', ', array_map(fn ($k) => $labels[$k], $missing)).'.');

            return;
        }

        $lines = array_slice($lines, 1);
        if (! $lines) {
            $this->addError('file', 'The file has headings but no rows.');

            return;
        }
        if (count($lines) > self::MAX_ROWS) {
            $this->addError('file', 'The file has '.count($lines).' rows. Import up to '.self::MAX_ROWS.' at a time.');

            return;
        }

        $cell = fn (array $line, string $key) => trim($line[$columns[$key]] ?? '');
        $contractors = Contractor::whereIn('clab_id', array_map(fn ($l) => strtoupper($cell($l, 'clab_id')), $lines))
            ->get()->keyBy(fn ($c) => strtoupper($c->clab_id));

        $seen = [];
        $this->rows = [];
        foreach ($lines as $line) {
            $clabId = strtoupper($cell($line, 'clab_id'));
            $row = $this->row($clabId, $cell($line, 'name'), $contractors[$clabId] ?? null, $this->statusKey($cell($line, 'status')), $cell($line, 'reason'), $cell($line, 'status'));

            if ($clabId !== '' && isset($seen[$clabId]) && ! $row['problem']) {
                $row['problem'] = 'Listed more than once in the file; only the first row is used.';
            }
            $seen[$clabId] = true;

            $this->rows[] = $row;
        }
    }

    /** One review row, with the reason it can't be applied (if any). */
    private function row(string $clabId, string $name, ?Contractor $contractor, ?string $to, string $reason, ?string $rawStatus = null): array
    {
        $problem = match (true) {
            $clabId === '' => 'CLAB ID is missing.',
            ! $contractor => 'No contractor with this CLAB ID.',
            Str::squish(Str::lower($name)) !== Str::squish(Str::lower($contractor->name)) => "Company name doesn't match CLAB records ({$contractor->name}).",
            ! $to => $rawStatus === '' ? 'Status is missing.' : "Unknown status \"{$rawStatus}\". Use ".Arr::join(array_column(Contractor::STATUSES, 'label'), ', ', ' or ').'.',
            trim($reason) === '' => 'Reason is missing.',
            mb_strlen($reason) > 500 => 'Reason is longer than 500 characters.',
            default => $contractor->statusChangeProblem($to),
        };

        return [
            'contractor_id' => $contractor?->id,
            'clab_id' => $contractor?->clab_id ?? $clabId,
            'name' => $contractor?->name ?? $name,
            'current' => $contractor?->status,
            'to' => $to,
            'reason' => trim($reason),
            'problem' => $problem,
            'result' => null,
        ];
    }

    /** Heading text => column index, matching loosely ("CLAB ID", "clabid", "Company Name", ...). */
    private function columns(array $headings): array
    {
        $aliases = [
            'clabid' => 'clab_id', 'clab' => 'clab_id', 'clabno' => 'clab_id',
            'companyname' => 'name', 'company' => 'name', 'contractor' => 'name', 'contractorname' => 'name', 'name' => 'name',
            'status' => 'status', 'newstatus' => 'status',
            'reason' => 'reason', 'remarks' => 'reason', 'remark' => 'reason',
        ];

        $columns = [];
        foreach ($headings as $i => $heading) {
            $key = $aliases[preg_replace('/[^a-z]/', '', strtolower($heading))] ?? null;
            if ($key && ! isset($columns[$key])) {
                $columns[$key] = $i;
            }
        }

        return $columns;
    }

    /** "Active", "ACTIVE" or "active" => "active"; anything else => null. */
    private function statusKey(string $value): ?string
    {
        $value = strtolower(trim($value));

        foreach (Contractor::STATUSES as $key => $meta) {
            if ($value === $key || $value === strtolower($meta['label'])) {
                return $key;
            }
        }

        return null;
    }

    #[Computed]
    public function readyCount(): int
    {
        return count(array_filter($this->rows, fn ($r) => ! $r['problem']));
    }

    /** Apply every row without a problem, re-checking each one in case it changed since the review. */
    public function applyChanges(): void
    {
        abort_if($this->applied || ! $this->rows, 400);

        $by = auth()->user()->name;
        $changed = 0;

        DB::transaction(function () use ($by, &$changed) {
            foreach ($this->rows as $i => $row) {
                if ($row['problem']) {
                    $this->rows[$i]['result'] = 'skipped';

                    continue;
                }

                $contractor = Contractor::find($row['contractor_id']);
                if (! $contractor || ($problem = $contractor->statusChangeProblem($row['to']))) {
                    $this->rows[$i]['problem'] = $problem ?? 'Contractor no longer exists.';
                    $this->rows[$i]['result'] = 'skipped';

                    continue;
                }

                $contractor->changeStatus($row['to'], $row['reason'], $by);
                $this->rows[$i]['result'] = 'changed';
                $changed++;
            }
        });

        $this->applied = true;
        Flux::modal('confirm-apply')->close();
        Flux::toast(variant: 'success', text: 'Status changed for '.$changed.' '.Str::plural('contractor', $changed).'.');
    }

    /** Back to step 1. Keeps the ticked contractors and form unless the changes were applied. */
    public function startOver(): void
    {
        if ($this->applied) {
            $this->reset('selected', 'newStatus', 'reason');
        }

        $this->reset('rows', 'applied', 'file');
        $this->resetValidation();
    }

    public function downloadTemplate(): StreamedResponse
    {
        ActivityLog::recordAction('downloaded', 'Change status template (CSV)', module: 'contractor');

        return response()->streamDownload(function () {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // so Excel opens it as UTF-8
            fputcsv($out, ['CLAB ID', 'Company name', 'Status', 'Reason'], escape: '');
            fputcsv($out, ['CLAB000123', 'Contoh Bina Sdn. Bhd.', 'Suspended', 'Annual return not submitted.'], escape: '');
            fclose($out);
        }, 'change-status-template.csv', ['Content-Type' => 'text/csv']);
    }

    public function render()
    {
        return view('livewire.contractors.change-status')->title('Change Status');
    }
}
