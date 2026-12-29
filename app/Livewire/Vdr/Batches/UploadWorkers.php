<?php

namespace App\Livewire\Vdr\Batches;

use App\Livewire\Concerns\OpensFromBatch;
use App\Models\ActivityLog;
use App\Models\Recruiter;
use App\Models\VdrBatch;
use App\Support\OptionLists;
use App\Support\SpreadsheetReader;
use App\Support\VdrBiodata;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * VDR > Batch > Upload workers (/vdr/batches/{batch}/upload-workers): many workers for a draft batch at once from an
 * Excel or CSV file, one per row, within the workorder's quota. In two steps, as in Labour > Change Status: the file is
 * read, then every row reviewed, and only rows without a problem are added. What a worker must have is the form's own
 * (VdrBiodata::rules()). Once the batch has left draft, it goes back to the batch page.
 */
class UploadWorkers extends Component
{
    use OpensFromBatch;
    use WithFileUploads;

    public const MAX_ROWS = 500;

    /**
     * The file's columns, in the template's order: heading, the other headings taken for it (letters only) and an
     * example. Those a worker must have (VdrBiodata::neededFor()) must be in the file.
     */
    public const COLUMNS = [
        'name' => ['heading' => 'Name', 'also' => ['worker', 'workername', 'fullname'], 'example' => 'Budi Santoso'],
        'gender' => ['heading' => 'Gender', 'also' => ['sex'], 'example' => 'Male'],
        'date_of_birth' => ['heading' => 'Date of birth', 'also' => ['dob', 'birthdate'], 'example' => '15/08/1995'],
        'place_of_birth' => ['heading' => 'Place of birth', 'also' => ['birthplace'], 'example' => 'Surabaya'],
        'passport_no' => ['heading' => 'Passport no.', 'also' => ['passport', 'passportnumber'], 'example' => 'C1234567'],
        'passport_issue_place' => ['heading' => 'Passport place of issue', 'also' => ['placeofissue', 'issueplace', 'passportissue'], 'example' => 'Surabaya'],
        'passport_expires_at' => ['heading' => 'Passport expiry', 'also' => ['passportexpirydate', 'passportexpires', 'passportexpired'], 'example' => '31/12/2031'],
        'biodata_type' => ['heading' => 'Biodata type', 'also' => ['biodata', 'ownclab'], 'example' => 'OWN BIO'],
        'trade' => ['heading' => 'Trade', 'also' => ['worktrade'], 'example' => 'General Worker'],
        'recruiter_id' => ['heading' => 'Recruiter', 'also' => ['recruitername', 'agency', 'agent'], 'example' => ''],
        'salary' => ['heading' => 'Salary', 'also' => ['salaryrm'], 'example' => '1700'],
        'nationality' => ['heading' => 'Country', 'also' => ['nationality'], 'example' => ''],
        'home_address' => ['heading' => 'Home address', 'also' => ['address'], 'example' => 'Jalan Merdeka 12, Surabaya'],
        'next_of_kin_name' => ['heading' => 'Next of kin', 'also' => ['nextofkinname'], 'example' => 'Siti Santoso'],
        'next_of_kin_relationship' => ['heading' => 'Relationship', 'also' => ['nextofkinrelationship'], 'example' => 'Wife'],
    ];

    /** Columns with a date: an Excel date is a number of days, and typed ones are day first. */
    private const DATES = ['passport_expires_at', 'date_of_birth'];

    public VdrBatch $batch;

    public $file;

    /** @var list<array{line: int, details: array<string, ?string>, recruiter: ?string, problem: ?string, note: ?string}> the review rows, by the file's row no. */
    #[Locked]
    public array $rows = [];

    #[Locked]
    public bool $applied = false;

    public function mount(VdrBatch $batch): void
    {
        $this->rememberFullPage();
        $this->batch = $batch;

        if (! $batch->canChangeWorkers()) {
            $this->backToBatch();
        }
    }

    public function review(): void
    {
        $this->validate(['file' => ['required', 'file', 'max:2048', 'mimes:csv,txt,xlsx']], ['file.mimes' => 'Upload a CSV or Excel (.xlsx) file.']);

        try {
            $lines = SpreadsheetReader::rows($this->file->getRealPath(), $this->file->getClientOriginalExtension());
        } catch (RuntimeException $e) {
            $this->addError('file', $e->getMessage());

            return;
        }

        // With each row's place in the file, so a problem can be found there
        $lines = collect($lines)->map(fn (array $cells, int $i) => ['no' => $i + 1, 'cells' => $cells])
            ->reject(fn (array $line) => implode('', $line['cells']) === '')->values()->all();
        $columns = $this->columns(array_shift($lines)['cells'] ?? []);
        $missing = array_diff_key(array_intersect_key(self::COLUMNS, VdrBiodata::neededFor($this->batch->workorder)), $columns);
        if ($missing) {
            $this->addError('file', 'The first row must have the column headings. Missing: '.implode(', ', array_column($missing, 'heading')).'.');

            return;
        }
        if (! $lines) {
            $this->addError('file', 'The file has headings but no rows.');

            return;
        }
        if (count($lines) > self::MAX_ROWS) {
            $this->addError('file', 'The file has '.count($lines).' rows. Upload up to '.self::MAX_ROWS.' at a time.');

            return;
        }

        $this->rows = $this->reviewed($lines, $columns);
    }

    /**
     * Every row with its details as SKIM keeps them and why it can't be added, if so.
     *
     * @param  list<array{no: int, cells: list<string>}>  $lines
     * @param  array<string, int>  $columns
     * @return list<array<string, mixed>>
     */
    private function reviewed(array $lines, array $columns): array
    {
        $trades = [];
        foreach (OptionLists::codes('work-trades') as $code => $name) {
            $trades[Str::lower($code)] = $trades[Str::lower(Str::squish($name))] = (string) $code;
        }
        $recruiters = Recruiter::all()->keyBy(fn (Recruiter $recruiter) => Str::lower(Str::squish($recruiter->name)));
        $cell = fn (array $line, string $key): string => Str::squish($line['cells'][$columns[$key] ?? -1] ?? '');
        $workorder = $this->batch->workorder;
        $left = $workorder->quotaLeft();

        $rows = [];
        $ready = [];
        foreach ($lines as $line) {
            $typed = collect(self::COLUMNS)->map(fn (array $column, string $key) => $cell($line, $key))->all();
            $recruiter = $recruiters[Str::lower($typed['recruiter_id'])] ?? null;

            $details = VdrBiodata::cleaned([
                ...$typed,
                ...collect(self::DATES)->mapWithKeys(fn (string $key) => [$key => self::date($typed[$key])])->all(),
                'gender' => ['m' => 'M', 'male' => 'M', 'f' => 'F', 'female' => 'F'][Str::lower($typed['gender'])] ?? $typed['gender'],
                'biodata_type' => VdrBiodata::typeNamed($typed['biodata_type'], $workorder),
                'trade' => $trades[Str::lower($typed['trade'])] ?? $typed['trade'],
                'salary' => preg_replace('/^rm|[,\s]/i', '', $typed['salary']),
                'recruiter_id' => $recruiter?->id,
            ]);

            $problem = match (true) {
                $typed['nationality'] !== '' && strcasecmp($typed['nationality'], $this->batch->country) !== 0 => "The batch is for workers from {$this->batch->country}, not {$typed['nationality']}.",
                $typed['recruiter_id'] !== '' && ! $recruiter?->is_active => "\"{$typed['recruiter_id']}\" is ".($recruiter ? 'hidden on' : 'not on').' the list of recruiters. Ask a Super Admin to '
                    .($recruiter ? 'show it again' : 'add it').' in Configuration > Labour > Recruiters.',
                default => $this->problem($details),
            } ?? match (true) {
                in_array($details['passport_no'], $ready, true) => 'Listed more than once in the file; only the first row is used.',
                count($ready) >= $left => 'No place left for them in the quota: it has '.$left.' '.Str::plural('place', $left).' left.',
                default => null,
            };
            if ($problem === null) {
                $ready[] = $details['passport_no'];
            }

            $former = $problem === null ? VdrBiodata::formerWorker($details['passport_no']) : null;
            $rows[] = [
                'line' => $line['no'],
                'details' => $details,
                'recruiter' => $recruiter?->name,
                'problem' => $problem,
                'note' => $former ? "Was in Labour before: {$former->name}, {$former->substatusLabel()}." : null,
            ];
        }

        return $rows;
    }

    /** The first thing wrong with a new worker's $details, by the form's rules, or null. */
    private function problem(array $details): ?string
    {
        return Validator::make($details, VdrBiodata::rules($this->batch, $details), VdrBiodata::messages($this->batch), array_map(lcfirst(...), VdrBiodata::LABELS))->errors()->first() ?: null;
    }

    /** The headings found => their column: written as in the template, or near enough ("PASSPORT NO", "DOB"). */
    private function columns(array $headings): array
    {
        $letters = fn (string $heading): string => preg_replace('/[^a-z]/', '', strtolower($heading));
        $columns = [];
        foreach (self::COLUMNS as $key => $column) {
            $index = collect($headings)->search(fn (string $heading) => in_array($letters($heading), [$letters($column['heading']), ...$column['also']], true));
            if ($index !== false) {
                $columns[$key] = $index;
            }
        }

        return $columns;
    }

    /**
     * A date as Y-m-d: an Excel date (a number of days, five digits since 1927), 31/12/1995 or 1995-12-31. Anything else
     * as typed, for the rules to refuse: a year alone too.
     */
    private static function date(string $value): string
    {
        if (preg_match('/^\d{5}(\.\d+)?$/', $value)) {
            return Carbon::create(1899, 12, 30)->addDays((int) $value)->toDateString();
        }
        [$year, $month, $day] = match (true) {
            preg_match('#^(\d{1,2})[/.-](\d{1,2})[/.-](\d{4})$#', $value, $m) === 1 => [$m[3], $m[2], $m[1]],
            preg_match('#^(\d{4})-(\d{1,2})-(\d{1,2})$#', $value, $m) === 1 => [$m[1], $m[2], $m[3]],
            default => [0, 0, 0],
        };

        return checkdate((int) $month, (int) $day, (int) $year) ? sprintf('%04d-%02d-%02d', $year, $month, $day) : $value;
    }

    /** A row's date for the review, "15 Aug 1995", or as typed when it isn't one. */
    public function shownDate(?string $date): string
    {
        $on = date_create_immutable_from_format('!Y-m-d', (string) $date);

        return $on && $on->format('Y-m-d') === $date ? $on->format('d M Y') : $date ?? '—';
    }

    #[Computed]
    public function readyCount(): int
    {
        return count(array_filter($this->rows, fn (array $row) => ! $row['problem']));
    }

    /** Add every row without a problem, checking each again in case something changed since the review. */
    public function apply(): void
    {
        abort_if($this->applied || ! $this->rows, 400);

        foreach ($this->rows as $i => $row) {
            $this->rows[$i]['problem'] ??= $this->problem($row['details']);
        }
        $ready = array_map(fn (array $row): array => $row['details'], array_filter($this->rows, fn (array $row): bool => $row['problem'] === null));
        foreach ($this->batch->addWorkers(auth()->user(), $ready, $this->file->getClientOriginalName()) as $i => $problem) {
            $this->rows[$i]['problem'] = $problem;
        }
        $this->applied = true;
        unset($this->readyCount);

        Flux::modal('confirm-upload')->close();
        $this->readyCount
            ? Flux::toast(variant: 'success', text: "{$this->counted($this->readyCount)} added to batch {$this->batch->batch_no}.")
            : Flux::toast(variant: 'warning', text: 'No worker was added: see why in each row.');
    }

    /** "1 worker", "12 workers". */
    public function counted(int $count): string
    {
        return $count.' '.Str::plural('worker', $count);
    }

    /** Back to the file. */
    public function startOver(): void
    {
        $this->reset('rows', 'applied', 'file');
        $this->resetValidation();
    }

    /** The headings, and an example row to replace, from the batch's country. */
    public function downloadTemplate(): StreamedResponse
    {
        ActivityLog::recordAction('downloaded', 'VDR workers template (CSV)', module: 'vdr');

        return response()->streamDownload(function (): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // so Excel opens it as UTF-8
            fputcsv($out, array_column(self::COLUMNS, 'heading'), escape: '');
            fputcsv($out, array_replace(array_map(fn (array $column): string => $column['example'], self::COLUMNS), ['nationality' => $this->batch->country]), escape: '');
            fclose($out);
        }, 'vdr-workers-template.csv', ['Content-Type' => 'text/csv']);
    }

    public function render(): View
    {
        return view('livewire.vdr.batches.upload-workers', [
            'tradeNames' => $this->rows ? OptionLists::names('work-trades') : [],
        ])->layout($this->batchLayout())->title('Upload Workers · Batch '.$this->batch->batch_no);
    }
}
