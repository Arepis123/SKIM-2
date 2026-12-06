<?php

namespace App\Livewire\Contractors;

use App\Models\Contractor;
use App\Support\SpreadsheetReader;
use Flux\Flux;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Contractor > Change Status: change the registration status of many contractors at once.
 * Step 1 picks the changes (tick contractors, or import a CSV/Excel file).
 * Step 2 reviews every row, and only rows without a problem are applied.
 */
#[Layout('layouts.app')]
class ChangeStatus extends Component
{
    use WithFileUploads;
    use WithPagination;

    public const MAX_ROWS = 500;

    public string $mode = 'select';

    /** "Select contractors" */
    public string $search = '';

    public string $statusFilter = '';

    /** @var list<int> */
    public array $selected = [];

    public string $newStatus = '';

    public string $reason = '';

    /** "Import file" */
    public $file;

    /**
     * Review rows: clab_id, name, contractor_id, current, to, reason, problem, result.
     * result is null before applying, then 'changed' or 'skipped'.
     *
     * @var list<array<string, mixed>>
     */
    public array $rows = [];

    public bool $applied = false;

    /** "Change status" on Contractor details > Status arrives with ?contractor=ID ticked. */
    public function mount(): void
    {
        if (($id = (int) request()->query('contractor')) && ($contractor = Contractor::find($id))) {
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

    #[Computed]
    public function contractors()
    {
        $term = trim($this->search);

        return Contractor::query()
            ->withCount(['workerRecords as expired_permits_count' => fn ($q) => $q
                ->where('status', 'active')->where('type', 'normal')->whereDate('permit_expires_at', '<', today())])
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
            ! $to => $rawStatus === '' ? 'Status is missing.' : "Unknown status \"{$rawStatus}\". Use Active, Pending, Suspended or Expired.",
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
