<?php

namespace App\Livewire\Labour;

use App\Livewire\Concerns\ViewOnlyInModule;
use App\Models\ActivityLog;
use App\Models\PoliceReport;
use App\Models\Worker;
use App\Models\WorkerStatusChange;
use App\Support\OptionLists;
use App\Support\SpreadsheetReader;
use Flux\Flux;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Labour > Change Status: change many workers' substatus at once (status follows the substatus). It opens on New
 * Change; its other tab, History, has every worker's status changes, whoever made them, newest first, and is all
 * view-only users see, as in Contractor > Change Status.
 * Same two steps as Contractor > Change Status: pick the changes (tick workers or import a file),
 * then review every row; only rows without a problem are applied.
 *
 * Runaway may come from CLAB's police report (PoliceReport) for workers it can't trace, usually two months
 * after their permit expired ("Police report due" lists them), but not always: staff tick "From a police report"
 * when it does. The report is then uploaded once, and each worker set to Runaway gets a link to it in their
 * documents.
 */
#[Layout('layouts.app')]
#[Title('Change Worker Status')]
class ChangeStatus extends Component implements ViewOnlyInModule
{
    use WithFileUploads;
    use WithPagination;

    public const MAX_ROWS = 500;

    private const POLICE_REPORT_MESSAGES = [
        'reportFile.required' => 'Attach the police report, or untick "From a police report".',
        'reportFile.mimes' => 'Upload the police report as a PDF, or a photo (JPG or PNG).',
        'reportDate.before_or_equal' => 'The report date cannot be in the future.',
    ];

    private const POLICE_REPORT_ATTRIBUTES = [
        'reportFile' => 'police report', 'reportNo' => 'report no.', 'reportDate' => 'report date', 'reportStation' => 'police station',
    ];

    private const TABS = ['change', 'history'];

    private const MODES = ['select', 'import'];

    /** History's sortable columns => what each sorts by. */
    private const HISTORY_SORTS = [
        'date' => 'worker_status_changes.changed_at',
        'passport' => 'workers.passport_no',
        'worker' => 'workers.name',
        'from' => 'worker_status_changes.from_substatus',
        'to' => 'worker_status_changes.to_substatus',
        'reason' => 'worker_status_changes.reason',
        'changed_by' => 'worker_status_changes.changed_by',
    ];

    /** The tab: "New Change" or "History". */
    #[Url(except: 'change')]
    public string $tab = 'change';

    /** New Change, how the workers are chosen: "Select from list" or "Import a file". */
    #[Url(except: 'select')]
    public string $mode = 'select';

    /** "Select from list" */
    public string $search = '';

    public string $statusFilter = '';

    /** Only workers a police report is due for: still active two months after their permit expired. */
    public bool $reportDue = false;

    /** Only runaway workers whose contractor said they are no longer with them: their permit is to be cancelled. */
    public bool $cancelPermitDue = false;

    /** @var list<int> */
    public array $selected = [];

    public string $newSubstatus = '';

    public string $reason = '';

    /** "Import a file" */
    public $file;

    /** Ticked when the change to Runaway comes from a police report: the report is then needed. */
    public bool $fromPoliceReport = false;

    /** The police report, for workers set to Runaway: its file, no., date and the station it was lodged at. */
    public $reportFile;

    public string $reportNo = '';

    public string $reportDate = '';

    public string $reportStation = '';

    /** @var list<array<string, mixed>> Review rows: worker_id, passport_no, name, contractor, current, to, reason, problem, result. */
    public array $rows = [];

    public bool $applied = false;

    /** "History" */
    public string $historySearch = '';

    public string $historySubstatus = '';

    public string $historySortBy = 'date';

    public string $historySortDirection = 'desc';

    /** @var ?list<string> See substatusChoices(). Private, so it's read again on every request. */
    private ?array $substatusChoices = null;

    public function viewOnlyModule(): string
    {
        return 'labour';
    }

    public function viewOnlyActions(): array
    {
        return ['sortHistory', 'clearHistoryFilters', 'gotoPage', 'nextPage', 'previousPage', 'setPage'];
    }

    public function viewOnlyProperties(): array
    {
        return ['historySearch', 'historySubstatus'];
    }

    /** "Change status" from All labours arrives with ?worker=ID ticked. */
    public function mount(): void
    {
        $this->tab = in_array($this->tab, self::TABS, true) ? $this->tab : 'change';
        $this->mode = in_array($this->mode, self::MODES, true) ? $this->mode : 'select';

        // View only: History alone
        if (! auth()->user()->canEdit($this->viewOnlyModule())) {
            $this->tab = 'history';

            return;
        }

        if ($id = (int) request()->query('worker')) {
            if ($worker = Worker::find($id)) {
                $this->tab = 'change';
                $this->mode = 'select';
                $this->selected = [$worker->id];
                $this->search = $worker->passport_no;
            }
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

    /** The two "due" filters can't both hold: a worker due a police report is still active, one due a Cancel Permit is Runaway. */
    public function updatedReportDue(): void
    {
        $this->cancelPermitDue = $this->cancelPermitDue && ! $this->reportDue;
        $this->resetPage();
    }

    public function updatedCancelPermitDue(): void
    {
        $this->reportDue = $this->reportDue && ! $this->cancelPermitDue;
        $this->resetPage();
    }

    public function updatedHistorySearch(): void
    {
        $this->resetPage('historyPage');
    }

    public function updatedHistorySubstatus(): void
    {
        $this->resetPage('historyPage');
    }

    public function clearHistoryFilters(): void
    {
        $this->reset('historySearch', 'historySubstatus');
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
     * Every worker's status changes, newest first unless sorted otherwise: by passport no., worker, reason or who
     * made it, and the substatus it went to.
     */
    #[Computed]
    public function history(): LengthAwarePaginator
    {
        $term = trim($this->historySearch);
        $like = '%'.$term.'%';
        $column = self::HISTORY_SORTS[$this->historySortBy] ?? self::HISTORY_SORTS['date'];

        return WorkerStatusChange::query()
            ->select('worker_status_changes.*')
            ->leftJoin('workers', 'workers.id', '=', 'worker_status_changes.worker_id')
            ->with('worker:id,name,passport_no')
            ->when($term !== '', fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->where('worker_status_changes.reason', 'like', $like)
                ->orWhere('worker_status_changes.changed_by', 'like', $like)
                ->orWhere('workers.passport_no', 'like', $like)
                ->orWhere('workers.name', 'like', $like)))
            ->when(in_array($this->historySubstatus, OptionLists::filterValues('substatuses'), true), fn (Builder $q) => $q->where('worker_status_changes.to_substatus', $this->historySubstatus))
            ->orderBy($column, $this->historySortDirection === 'asc' ? 'asc' : 'desc')
            ->orderByDesc('worker_status_changes.changed_at')
            ->orderByDesc('worker_status_changes.id')
            ->paginate(15, pageName: 'historyPage');
    }

    /** A police report only goes with Runaway. */
    public function updatedNewSubstatus(): void
    {
        if ($this->newSubstatus !== Worker::POLICE_REPORT_SUBSTATUS) {
            $this->fromPoliceReport = false;
        }
    }

    #[Computed]
    public function workers()
    {
        $term = '%'.trim($this->search).'%';

        return Worker::query()
            ->select('workers.*')
            ->join('contractors', 'contractors.id', '=', 'workers.contractor_id')
            ->with('contractor')
            ->when(trim($this->search) !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('workers.name', 'like', $term)
                ->orWhere('workers.passport_no', 'like', $term)
                ->orWhere('contractors.name', 'like', $term)
                ->orWhere('contractors.clab_id', 'like', $term)))
            ->when(array_key_exists($this->statusFilter, Worker::STATUSES), fn ($q) => $q->where('workers.status', $this->statusFilter))
            ->when($this->reportDue, fn ($q) => $q->policeReportDue())
            ->when($this->cancelPermitDue, fn ($q) => $q->cancelPermitDue()->with('latestRunawayCheck'))
            ->orderBy('workers.name')
            ->paginate(10);
    }

    public function toggle(int $id): void
    {
        $this->selected = in_array($id, $this->selected, true)
            ? array_values(array_diff($this->selected, [$id]))
            : [...$this->selected, $id];
    }

    /** Tick or untick every worker on the current page. */
    public function togglePage(): void
    {
        $ids = $this->workers->pluck('id')->all();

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
        $this->updatedNewSubstatus();
        $this->validate([
            'selected' => ['required', 'array', 'max:'.self::MAX_ROWS],
            'newSubstatus' => ['required', Rule::in($this->substatusChoices())],
            'reason' => ['required', 'string', 'max:500'],
        ] + ($this->fromPoliceReport ? $this->policeReportRules() : []), [
            'selected.required' => 'Tick at least one worker.',
        ] + self::POLICE_REPORT_MESSAGES, ['newSubstatus' => 'new substatus'] + self::POLICE_REPORT_ATTRIBUTES);

        $this->rows = Worker::with('contractor')->whereIn('id', $this->selected)->orderBy('name')->get()
            ->map(fn (Worker $w) => $this->row($w->passport_no, $w->name, $w, $this->newSubstatus, $this->reason))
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

        if ($missing = array_diff(['passport_no', 'name', 'substatus', 'reason'], array_keys($columns))) {
            $labels = ['passport_no' => 'Passport no.', 'name' => 'Worker name', 'substatus' => 'Substatus', 'reason' => 'Reason'];
            $this->addError('file', 'The first row must have the column headings Passport no., Worker name, Substatus and Reason. Missing: '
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
        // Someone who came back has an old record too: the one they have now is meant (then the active one, or the latest)
        $passportNo = fn (array $line): string => (string) Worker::cleanPassportNo($cell($line, 'passport_no'));
        $workers = Worker::with('contractor', 'cameBackAs.contractor')->whereIn('passport_no', array_map($passportNo, $lines))
            ->get()->sortBy(fn ($w) => [$w->came_back_as_id === null, $w->status === 'active', $w->id])->keyBy(fn ($w) => strtoupper($w->passport_no));

        $seen = [];
        $rows = [];
        foreach ($lines as $line) {
            $passport = $passportNo($line);
            $raw = $cell($line, 'substatus');
            $row = $this->row($passport, $cell($line, 'name'), $workers[$passport] ?? null, $this->substatusFor($raw), $cell($line, 'reason'), $raw);

            if ($passport !== '' && isset($seen[$passport]) && ! $row['problem']) {
                $row['problem'] = 'Listed more than once in the file; only the first row is used.';
            }
            // Their passport was replaced since, so only the old record still has this no.
            if (! $row['problem'] && ($now = $workers[$passport]->cameBackAs)) {
                $row['problem'] = "This is their old record: they came back as a new worker, now {$workers[$passport]->cameBackTo()}, with passport no. {$now->passport_no}. Use that no. in the file.";
            }
            $seen[$passport] = true;

            $rows[] = $row;
        }

        // From a police report: it goes to the workers the file sets to Runaway
        if ($this->fromPoliceReport) {
            $this->validate($this->policeReportRules(), self::POLICE_REPORT_MESSAGES, self::POLICE_REPORT_ATTRIBUTES);

            if (! collect($rows)->contains(fn (array $row) => ! $row['problem'] && $row['to'] === Worker::POLICE_REPORT_SUBSTATUS)) {
                $this->addError('fromPoliceReport', 'No row sets a worker to Runaway, so the police report would go to no one. Untick "From a police report", or check the file.');

                return;
            }
        }

        $this->rows = $rows;
    }

    /** @return array<string, list<string>> */
    private function policeReportRules(): array
    {
        return [
            'reportFile' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
            'reportNo' => ['required', 'string', 'max:50'],
            'reportDate' => ['required', 'date', 'before_or_equal:today'],
            'reportStation' => ['nullable', 'string', 'max:100'],
        ];
    }

    /** From a police report: how many of the rows ready to apply set a worker to Runaway (each gets the report). */
    #[Computed]
    public function reportCount(): int
    {
        return $this->usesPoliceReport()
            ? count(array_filter($this->rows, fn (array $row) => ! $row['problem'] && $row['to'] === Worker::POLICE_REPORT_SUBSTATUS))
            : 0;
    }

    /** Ticked "From a police report" and attached it. */
    private function usesPoliceReport(): bool
    {
        return $this->fromPoliceReport && $this->reportFile;
    }

    /** One review row, with the reason it can't be applied (if any). */
    private function row(string $passport, string $name, ?Worker $worker, ?string $to, string $reason, ?string $raw = null): array
    {
        $problem = match (true) {
            $passport === '' => 'Passport no. is missing.',
            ! $worker => 'No worker with this passport no.',
            Str::squish(Str::lower($name)) !== Str::squish(Str::lower($worker->name)) => "Worker name doesn't match CLAB records ({$worker->name}).",
            ! $to => $raw === '' ? 'Substatus is missing.' : "Unknown substatus \"{$raw}\".",
            trim($reason) === '' => 'Reason is missing.',
            mb_strlen($reason) > 500 => 'Reason is longer than 500 characters.',
            default => $worker->substatusChangeProblem($to),
        };

        return [
            'worker_id' => $worker?->id,
            'passport_no' => $worker?->passport_no ?? $passport,
            'name' => $worker?->name ?? $name,
            'contractor' => $worker?->contractor->name,
            'contractor_id' => $worker?->contractor_id,
            'current' => $worker?->substatus,
            'current_status' => $worker?->status,
            'to' => $to,
            'reason' => trim($reason),
            'problem' => $problem,
            'result' => null,
        ];
    }

    /** Heading text => column index, matching loosely ("Passport No.", "passport", "Worker Name", ...). */
    private function columns(array $headings): array
    {
        $aliases = [
            'passportno' => 'passport_no', 'passport' => 'passport_no', 'passportnumber' => 'passport_no',
            'workername' => 'name', 'worker' => 'name', 'name' => 'name',
            'substatus' => 'substatus', 'newsubstatus' => 'substatus', 'status' => 'substatus',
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

    /**
     * The substatuses staff may choose (Configuration > Labour > Substatuses, hidden ones left out), read once a request.
     *
     * @return list<string>
     */
    private function substatusChoices(): array
    {
        return $this->substatusChoices ??= OptionLists::values('substatuses');
    }

    /** "RUNAWAY", "runaway" or "Runaway" => "Runaway"; anything else (a hidden substatus too) => null. */
    private function substatusFor(string $value): ?string
    {
        foreach ($this->substatusChoices() as $substatus) {
            if (strcasecmp(Str::squish($value), $substatus) === 0) {
                return $substatus;
            }
        }

        return null;
    }

    #[Computed]
    public function readyCount(): int
    {
        return count(array_filter($this->rows, fn ($r) => ! $r['problem']));
    }

    /**
     * Apply every row without a problem, re-checking each one in case it changed since the review. The police report
     * is kept once, and linked to each worker set to Runaway.
     */
    public function applyChanges(): void
    {
        abort_if($this->applied || ! $this->rows, 400);

        $by = auth()->user()->name;
        $changed = 0;
        $report = null;

        DB::transaction(function () use ($by, &$changed, &$report) {
            foreach ($this->rows as $i => $row) {
                if ($row['problem']) {
                    $this->rows[$i]['result'] = 'skipped';

                    continue;
                }

                $worker = Worker::find($row['worker_id']);
                $problem = match (true) {
                    ! $worker => 'Worker no longer exists.',
                    ! in_array($row['to'], $this->substatusChoices(), true) => "{$row['to']} is no longer a substatus to choose.",
                    default => $worker->substatusChangeProblem($row['to']),
                };
                if ($problem) {
                    $this->rows[$i]['problem'] = $problem;
                    $this->rows[$i]['result'] = 'skipped';

                    continue;
                }

                $worker->changeSubstatus($row['to'], $row['reason'], $by);
                if ($row['to'] === Worker::POLICE_REPORT_SUBSTATUS && $this->usesPoliceReport()) {
                    $report ??= PoliceReport::record($this->reportFile, $this->reportNo, $this->reportDate, $this->reportStation, $by);
                    $report->linkTo($worker, auth()->user());
                }
                $this->rows[$i]['result'] = 'changed';
                $changed++;
            }
        });

        $this->applied = true;
        Flux::modal('confirm-apply')->close();
        $linked = $report?->documents()->count() ?? 0;
        Flux::toast(variant: 'success', text: 'Status changed for '.$changed.' '.Str::plural('worker', $changed).'.'
            .($report ? " Police report {$report->report_no} added to the documents of {$linked} ".Str::plural('worker', $linked).'.' : ''));
    }

    /** Back to step 1. Keeps the ticked workers and form unless the changes were applied. */
    public function startOver(): void
    {
        if ($this->applied) {
            $this->reset('selected', 'newSubstatus', 'reason', 'fromPoliceReport', 'reportFile', 'reportNo', 'reportDate', 'reportStation');
        }

        $this->reset('rows', 'applied', 'file');
        $this->resetValidation();
    }

    public function downloadTemplate(): StreamedResponse
    {
        ActivityLog::recordAction('downloaded', 'Change status template (CSV)', module: 'labour');

        return response()->streamDownload(function () {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // so Excel opens it as UTF-8
            fputcsv($out, ['Passport no.', 'Worker name', 'Substatus', 'Reason'], escape: '');
            fputcsv($out, ['A1234567', 'Budi Santoso', 'Runaway', 'Did not report to site since 1 Dec.'], escape: '');
            fputcsv($out, ['B7654321', 'Agus Wijaya', 'Runaway', 'Permit expired over 2 months; police report lodged.'], escape: '');
            fclose($out);
        }, 'worker-status-template.csv', ['Content-Type' => 'text/csv']);
    }
}
