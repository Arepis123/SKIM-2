<?php

namespace App\Livewire\Labour;

use App\Models\PoliceReport;
use App\Models\Worker;
use App\Support\SpreadsheetReader;
use Flux\Flux;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Labour > Change Status: change many workers' substatus at once (status follows the substatus).
 * Same two steps as Contractor > Change Status: pick the changes (tick workers or import a file),
 * then review every row; only rows without a problem are applied.
 *
 * Cancel Permit may come from CLAB's police report (PoliceReport) for workers it can't trace, usually two months
 * after their permit expired ("Police report due" lists them), but not always: staff tick "From a police report"
 * when it does. The report is then uploaded once, and each worker set to Cancel Permit gets a link to it in their
 * documents.
 */
#[Layout('layouts.app')]
#[Title('Change worker status')]
class ChangeStatus extends Component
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

    public string $mode = 'select';

    /** "Select workers" */
    public string $search = '';

    public string $statusFilter = '';

    /** Only workers a police report is due for: still active two months after their permit expired. */
    public bool $reportDue = false;

    /** @var list<int> */
    public array $selected = [];

    public string $newSubstatus = '';

    public string $reason = '';

    /** "Import file" */
    public $file;

    /** Ticked when the change to Cancel Permit comes from a police report: the report is then needed. */
    public bool $fromPoliceReport = false;

    /** The police report, for workers set to Cancel Permit: its file, no., date and the station it was lodged at. */
    public $reportFile;

    public string $reportNo = '';

    public string $reportDate = '';

    public string $reportStation = '';

    /** @var list<array<string, mixed>> Review rows: worker_id, passport_no, name, contractor, current, to, reason, problem, result. */
    public array $rows = [];

    public bool $applied = false;

    /** "Change status" from All labours arrives with ?worker=ID ticked. */
    public function mount(): void
    {
        if ($id = (int) request()->query('worker')) {
            if ($worker = Worker::find($id)) {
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

    public function updatedReportDue(): void
    {
        $this->resetPage();
    }

    /** A police report only goes with Cancel Permit. */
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
            'newSubstatus' => ['required', Rule::in(Worker::SUBSTATUSES)],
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
        $workers = Worker::with('contractor')->whereIn('passport_no', array_map(fn ($l) => strtoupper($cell($l, 'passport_no')), $lines))
            ->get()->keyBy(fn ($w) => strtoupper($w->passport_no));

        $seen = [];
        $rows = [];
        foreach ($lines as $line) {
            $passport = strtoupper($cell($line, 'passport_no'));
            $raw = $cell($line, 'substatus');
            $row = $this->row($passport, $cell($line, 'name'), $workers[$passport] ?? null, $this->substatusFor($raw), $cell($line, 'reason'), $raw);

            if ($passport !== '' && isset($seen[$passport]) && ! $row['problem']) {
                $row['problem'] = 'Listed more than once in the file; only the first row is used.';
            }
            $seen[$passport] = true;

            $rows[] = $row;
        }

        // From a police report: it goes to the workers the file sets to Cancel Permit
        if ($this->fromPoliceReport) {
            $this->validate($this->policeReportRules(), self::POLICE_REPORT_MESSAGES, self::POLICE_REPORT_ATTRIBUTES);

            if (! collect($rows)->contains(fn (array $row) => ! $row['problem'] && $row['to'] === Worker::POLICE_REPORT_SUBSTATUS)) {
                $this->addError('fromPoliceReport', 'No row sets a worker to Cancel Permit, so the police report would go to no one. Untick "From a police report", or check the file.');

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

    /** From a police report: how many of the rows ready to apply set a worker to Cancel Permit (each gets the report). */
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

    /** "RUNAWAY", "runaway" or "Runaway" => "Runaway"; anything else => null. */
    private function substatusFor(string $value): ?string
    {
        foreach (Worker::SUBSTATUSES as $substatus) {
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
     * is kept once, and linked to each worker set to Cancel Permit.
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
                if (! $worker || ($problem = $worker->substatusChangeProblem($row['to']))) {
                    $this->rows[$i]['problem'] = $problem ?? 'Worker no longer exists.';
                    $this->rows[$i]['result'] = 'skipped';

                    continue;
                }

                $worker->changeSubstatus($row['to'], $row['reason'], $by);
                if ($row['to'] === Worker::POLICE_REPORT_SUBSTATUS && $this->usesPoliceReport()) {
                    $report ??= PoliceReport::record($this->reportFile, $this->reportNo, $this->reportDate, $this->reportStation, $by);
                    $report->linkTo($worker, $by);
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
        return response()->streamDownload(function () {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // so Excel opens it as UTF-8
            fputcsv($out, ['Passport no.', 'Worker name', 'Substatus', 'Reason'], escape: '');
            fputcsv($out, ['A1234567', 'Budi Santoso', 'Runaway', 'Did not report to site since 1 Dec.'], escape: '');
            fputcsv($out, ['B7654321', 'Agus Wijaya', 'Cancel Permit', 'Permit expired over 2 months; police report lodged.'], escape: '');
            fclose($out);
        }, 'worker-status-template.csv', ['Content-Type' => 'text/csv']);
    }
}
