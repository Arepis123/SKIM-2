<?php

namespace App\Livewire\Vdr\Candidates;

use App\Models\ActivityLog;
use App\Models\Contractor;
use App\Models\Recruiter;
use App\Models\VdrBiodata;
use App\Support\OptionLists;
use App\Support\SpreadsheetReader;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * VDR > Candidates > Upload (/vdr/candidates/upload): many candidates at once from an Excel or CSV file, one per row. In
 * two steps, as in Labour > Change Status: the file is read, then every row reviewed, and only rows without a problem are
 * added. What a candidate must have is the form's own (VdrBiodata::rules()).
 */
#[Layout('layouts.app')]
#[Title('Upload Candidates')]
class Import extends Component
{
    use WithFileUploads;

    public const MAX_ROWS = 500;

    /**
     * The file's columns, in the template's order: heading, whether the file must have it, the other headings taken for
     * it (letters only) and an example.
     */
    public const COLUMNS = [
        'name' => ['heading' => 'Name', 'required' => true, 'also' => ['candidate', 'candidatename', 'worker', 'workername', 'fullname'], 'example' => 'Budi Santoso'],
        'passport_no' => ['heading' => 'Passport no.', 'required' => true, 'also' => ['passport', 'passportnumber'], 'example' => 'C1234567'],
        'passport_expires_at' => ['heading' => 'Passport expiry', 'required' => true, 'also' => ['passportexpirydate', 'passportexpires'], 'example' => '31/12/2031'],
        'gender' => ['heading' => 'Gender', 'required' => true, 'also' => ['sex'], 'example' => 'Male'],
        'date_of_birth' => ['heading' => 'Date of birth', 'required' => true, 'also' => ['dob', 'birthdate'], 'example' => '15/08/1995'],
        'nationality' => ['heading' => 'Country', 'required' => true, 'also' => ['nationality'], 'example' => 'Indonesia'],
        'type' => ['heading' => 'Biodata', 'required' => true, 'also' => ['biodatatype', 'ownclab'], 'example' => 'OWN'],
        'contractor_id' => ['heading' => 'CLAB ID', 'required' => false, 'also' => ['contractorclabid', 'clabno'], 'example' => 'CLAB001234'],
        'trade' => ['heading' => 'Trade', 'required' => true, 'also' => ['worktrade'], 'example' => 'General Worker'],
        'recruiter_id' => ['heading' => 'Recruiter', 'required' => false, 'also' => ['agency', 'agent'], 'example' => ''],
        'salary' => ['heading' => 'Salary', 'required' => false, 'also' => ['salaryrm'], 'example' => '1700'],
        'place_of_birth' => ['heading' => 'Place of birth', 'required' => false, 'also' => ['birthplace'], 'example' => 'Surabaya'],
        'passport_issue_place' => ['heading' => 'Passport place of issue', 'required' => false, 'also' => ['placeofissue', 'issueplace'], 'example' => 'Surabaya'],
        'home_address' => ['heading' => 'Home address', 'required' => false, 'also' => ['address'], 'example' => 'Jalan Merdeka 12, Surabaya'],
        'next_of_kin_name' => ['heading' => 'Next of kin', 'required' => false, 'also' => ['nextofkinname'], 'example' => 'Siti Santoso'],
        'next_of_kin_relationship' => ['heading' => 'Relationship', 'required' => false, 'also' => ['nextofkinrelationship'], 'example' => 'Wife'],
        'reference_no' => ['heading' => 'Reference no.', 'required' => false, 'also' => ['reference', 'refno'], 'example' => ''],
        'received_at' => ['heading' => 'Date received', 'required' => false, 'also' => ['received', 'receiveddate'], 'example' => ''],
    ];

    /** Columns with a date: an Excel date is a number of days, and typed ones are day first. */
    private const DATES = ['passport_expires_at', 'date_of_birth', 'received_at'];

    public $file;

    /** @var list<array{line: int, details: array<string, ?string>, contractor: ?string, recruiter: ?string, problem: ?string, note: ?string}> the review rows, by the file's row no. */
    #[Locked]
    public array $rows = [];

    #[Locked]
    public bool $applied = false;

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
        $missing = array_diff_key(array_filter(self::COLUMNS, fn (array $column) => $column['required']), $columns);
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
        $contractors = Contractor::whereIn('clab_id', array_unique(array_map(fn (array $line) => Str::upper($cell($line, 'contractor_id')), $lines)))
            ->get()->keyBy(fn (Contractor $contractor) => Str::upper($contractor->clab_id));

        $rows = [];
        $seen = [];
        foreach ($lines as $line) {
            $typed = collect(self::COLUMNS)->map(fn (array $column, string $key) => $cell($line, $key))->all();
            $contractor = $contractors[Str::upper($typed['contractor_id'])] ?? null;
            $recruiter = $recruiters[Str::lower($typed['recruiter_id'])] ?? null;

            $details = VdrBiodata::cleaned([
                ...$typed,
                ...collect(self::DATES)->mapWithKeys(fn (string $key) => [$key => self::date($typed[$key])])->all(),
                'gender' => ['m' => 'M', 'male' => 'M', 'f' => 'F', 'female' => 'F'][Str::lower($typed['gender'])] ?? $typed['gender'],
                'nationality' => self::like($typed['nationality'], VdrBiodata::COUNTRIES),
                'type' => Str::lower($typed['type']),
                'trade' => $trades[Str::lower($typed['trade'])] ?? $typed['trade'],
                'salary' => preg_replace('/^rm|[,\s]/i', '', $typed['salary']),
                'contractor_id' => $contractor?->id,
                'recruiter_id' => $recruiter?->id,
            ]);

            $keys = array_filter([$details['passport_no'], $details['reference_no'] === null ? null : 'ref '.$details['reference_no']]);
            $problem = match (true) {
                $typed['contractor_id'] !== '' && ! $contractor => "No contractor has the CLAB ID \"{$typed['contractor_id']}\".",
                $contractor && $details['type'] === 'clab' => 'CLAB biodata is open to any contractor: leave the CLAB ID blank, or make it OWN.',
                $typed['recruiter_id'] !== '' && ! $recruiter?->is_active => "\"{$typed['recruiter_id']}\" is ".($recruiter ? 'hidden on' : 'not on').' the list of recruiters. Leave it blank, or ask a Super Admin to '
                    .($recruiter ? 'show it again' : 'add it').' in Configuration > Labour > Recruiters.',
                default => $this->problem($details),
            } ?? (array_intersect($keys, $seen) ? 'Listed more than once in the file; only the first row is used.' : null);
            if ($problem === null) {
                array_push($seen, ...$keys);
            }

            $former = $problem === null ? VdrBiodata::formerWorker($details['passport_no']) : null;
            $rows[] = [
                'line' => $line['no'],
                'details' => $details,
                'contractor' => $contractor?->name,
                'recruiter' => $recruiter?->name,
                'problem' => $problem,
                'note' => $former ? "Was in Labour before: {$former->name}, {$former->substatusLabel()}." : null,
            ];
        }

        return $rows;
    }

    /** The first thing wrong with a new candidate's $details, by the form's rules, or null. */
    private function problem(array $details): ?string
    {
        return Validator::make($details, VdrBiodata::rules($details), VdrBiodata::messages(), array_map(lcfirst(...), VdrBiodata::LABELS))->errors()->first() ?: null;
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

    /** $value as it is written in $choices, whatever its capitals; as typed if it isn't one of them. */
    private static function like(string $value, array $choices): string
    {
        return collect($choices)->first(fn (string $choice) => strcasecmp($choice, $value) === 0, $value);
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

        $this->rows = DB::transaction(fn (): array => array_map($this->added(...), $this->rows), attempts: 3);
        $this->applied = true;
        unset($this->readyCount);
        $added = $this->counted($this->readyCount);
        if ($this->readyCount) {
            ActivityLog::recordAction('created', "{$added} uploaded from {$this->file->getClientOriginalName()}", module: 'vdr');
        }
        Flux::modal('confirm-upload')->close();
        Flux::toast(variant: 'success', text: "{$added} added.");
    }

    /**
     * A row once its candidate is added, or with why they weren't.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function added(array $row): array
    {
        $row['problem'] ??= $this->problem($row['details']);
        if ($row['problem'] === null) {
            try {
                $row['details']['reference_no'] = VdrBiodata::register($row['details'])->reference_no;
            } catch (ValidationException $someoneWasFirst) {
                $row['problem'] = $someoneWasFirst->getMessage();
            }
        }

        return $row;
    }

    /** "1 candidate", "12 candidates". */
    public function counted(int $count): string
    {
        return $count.' '.Str::plural('candidate', $count);
    }

    /** Back to the file. */
    public function startOver(): void
    {
        $this->reset('rows', 'applied', 'file');
        $this->resetValidation();
    }

    /** The headings, and an example row to replace. */
    public function downloadTemplate(): StreamedResponse
    {
        ActivityLog::recordAction('downloaded', 'Candidates template (CSV)', module: 'vdr');

        return response()->streamDownload(function (): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // so Excel opens it as UTF-8
            fputcsv($out, array_column(self::COLUMNS, 'heading'), escape: '');
            fputcsv($out, array_column(self::COLUMNS, 'example'), escape: '');
            fclose($out);
        }, 'candidates-template.csv', ['Content-Type' => 'text/csv']);
    }

    public function render(): View
    {
        return view('livewire.vdr.candidates.import', [
            'tradeNames' => $this->rows ? OptionLists::names('work-trades') : [],
        ]);
    }
}
