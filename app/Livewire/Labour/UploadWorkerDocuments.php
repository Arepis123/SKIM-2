<?php

namespace App\Livewire\Labour;

use App\Models\Worker;
use App\Models\WorkerDocument;
use App\Models\WorkerPastPassport;
use App\Models\WorkerPastPermit;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Labour > All labours > Labour details > Upload documents (/labour/workers/{worker}/documents/upload): several
 * files at once (the legacy "Attach Multiple Files"), each with its type (guessed from the file name), document no.
 * and description. Each is kept as the next version of its type. A PLKS or passport with a different no. also changes
 * the worker's permit no. or passport no., and staff say which it is (numberChoices), as on Edit Worker: a new one, with
 * its expiry (newDetails), keeps the one it replaces among the past ones (Worker::replacing), and a new passport moves
 * the one now to Old passport no.; a mistake put right changes the no. in place and keeps nothing (Worker::correcting).
 */
#[Layout('layouts.app')]
class UploadWorkerDocuments extends Component
{
    use WithFileUploads;

    public const MAX_UPLOADS = 10;

    public Worker $worker;

    /** Files just chosen: moved into $files, one row each in $uploads. */
    public $incoming = [];

    public array $files = [];

    /** @var list<array{type: string, file_no: string, description: string}> */
    public array $uploads = [];

    /** @var array<string, string> passport, permit => new or correction: what an upload changing the worker's no. is */
    public array $numberChoices = [];

    /** @var array{passport: array{issue_place: string, expires_at: string, reason: string}, permit: array{expires_at: string}} a new one's details */
    public array $newDetails = ['passport' => ['issue_place' => '', 'expires_at' => '', 'reason' => ''], 'permit' => ['expires_at' => '']];

    public function mount(Worker $worker): void
    {
        $this->worker = $worker->load('contractor');
    }

    /** Files chosen: one row each, with a guessed type and the worker's current number. */
    public function updatedIncoming(): void
    {
        try {
            $this->validate(['incoming.*' => ['file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:10240']], [], ['incoming.*' => 'file']);
        } catch (ValidationException $e) {
            $this->reset('incoming');

            throw $e;
        }

        foreach ((array) $this->incoming as $file) {
            if (count($this->files) >= self::MAX_UPLOADS) {
                $this->addError('incoming', 'Up to '.self::MAX_UPLOADS.' files at a time.');
                break;
            }

            [$type, $description] = WorkerDocument::guess($file->getClientOriginalName());
            $this->files[] = $file;
            $this->uploads[] = ['type' => $type, 'file_no' => $this->defaultFileNo($type), 'description' => $description];
        }

        $this->reset('incoming');
    }

    /**
     * Changing a row's type refills its document no. from the worker's record. A choice made for a no. that no longer
     * changes the worker's goes.
     */
    public function updatedUploads($value, string $key): void
    {
        [$index, $field] = explode('.', $key);
        if ($field === 'type') {
            $this->uploads[$index]['file_no'] = $this->defaultFileNo($value);
        }
        $this->numberChoices = array_intersect_key($this->numberChoices, $this->numberChanges());
    }

    private function defaultFileNo(string $type): string
    {
        $field = WorkerDocument::FILE_NO_FIELDS[$type] ?? null;

        return $field ? (string) $this->worker->{$field} : '';
    }

    public function removeUpload(int $index): void
    {
        unset($this->files[$index], $this->uploads[$index]);
        $this->files = array_values($this->files);
        $this->uploads = array_values($this->uploads);
        $this->numberChoices = array_intersect_key($this->numberChoices, $this->numberChanges());
    }

    public function resetUploads(): void
    {
        $this->reset('incoming', 'files', 'uploads', 'numberChoices', 'newDetails');
        $this->resetValidation();
    }

    public function submit()
    {
        // A PLKS or passport no. may become the worker's own, so each is checked like the field it updates.
        $this->withValidator(fn ($validator) => $validator->after(function ($validator) {
            foreach ($this->uploads as $i => $row) {
                if ($problem = $this->fileNoProblem($row['type'] ?? '', (string) self::fileNo($row))) {
                    $validator->errors()->add("uploads.{$i}.file_no", $problem);
                }
            }
        }))->validate([
            'files' => ['required', 'array', 'max:'.self::MAX_UPLOADS],
            'uploads.*.type' => ['required', Rule::in(array_keys(WorkerDocument::TYPES))],
            'uploads.*.file_no' => ['nullable', 'string', 'max:40'],
            'uploads.*.description' => ['nullable', 'string', 'max:200', 'required_if:uploads.*.type,other'],
            ...$this->numberRules(),
        ], [
            'files.required' => 'Choose at least one file.',
            'uploads.*.description.required_if' => 'Specify what this document is.',
            'numberChoices.*.required' => 'Choose whether it is a new one or corrects the no. on record.',
            'newDetails.passport.expires_at.after' => 'The new passport must not have expired.',
            'newDetails.permit.expires_at.after' => 'The new permit must expire after the one now.',
            'newDetails.permit.expires_at.before_or_equal' => 'A work permit lasts a year: the new permit can expire at most '
                .Worker::latestPermitExpiry($this->worker->permit_expires_at)->format('d M Y').'.',
        ], [
            'uploads.*.type' => 'type', 'uploads.*.file_no' => 'document no.', 'uploads.*.description' => 'description',
            'newDetails.passport.issue_place' => 'place of issue', 'newDetails.passport.expires_at' => 'passport expiry', 'newDetails.passport.reason' => 'reason for change', 'newDetails.permit.expires_at' => 'permit expiry',
        ]);

        $changes = $this->numberChanges();
        [$corrections, $replacements] = $this->numberUpdates($changes);
        $before = ['passport' => $this->worker->passport_no, 'permit' => $this->worker->permit_no];
        $count = count($this->files);

        DB::transaction(function () use ($corrections, $replacements) {
            // Numbers first, so a new passport's files are already named after it.
            if ($corrections) {
                $this->worker->correctDetails($corrections);
            }
            if ($replacements) {
                $uploaded = collect(['passport_no' => 'passport', 'permit_no' => 'PLKS'])->intersectByKeys($replacements)->implode(' and ');
                Worker::replacing("New {$uploaded} uploaded", fn () => $this->worker->update($replacements),
                    isset($replacements['passport_no']) ? trim((string) $this->newDetails['passport']['reason']) ?: null : null);
            }
            foreach ($this->files as $i => $file) {
                $row = $this->uploads[$i];
                WorkerDocument::store($this->worker, $file, $row['type'], auth()->user(), self::fileNo($row), $row['description']);
            }
        });

        session()->flash('toast', collect($changes)->map(fn (string $no, string $type) => match (true) {
            $type === 'passport' && isset($replacements['passport_no']) => "New passport {$no}; {$before['passport']} is now the old passport no.",
            $type === 'passport' => "Passport no. corrected to {$no}.",
            isset($replacements['permit_no']) => "New permit {$no}, expiring ".Carbon::parse($replacements['permit_expires_at'])->format('d M Y').'.',
            $before['permit'] === null => "Permit no. set to {$no}.",
            default => "Permit no. corrected to {$no}.",
        })->prepend($count.' '.str('document')->plural($count).' uploaded.')->implode(' '));

        return $this->redirect(route('labour.workers.show', ['worker' => $this->worker, 'tab' => 'documents']), navigate: true);
    }

    /** A row's document no. as it is kept: in capitals, and a passport's without spaces. */
    private static function fileNo(array $row): ?string
    {
        $no = (string) ($row['file_no'] ?? '');

        return ($row['type'] ?? null) === 'passport' ? Worker::cleanPassportNo($no) : (strtoupper(trim($no)) ?: null);
    }

    /** Why a row's document no. can't be used, or null. Only a PLKS, a passport and a police report need one. */
    private function fileNoProblem(string $type, string $no): ?string
    {
        // Someone who came back has a record for each time, and none of their own nos. is in the way, nor the right passport
        // no. on old records missed because of a mistake in it, which this upload puts right
        $takenByAnother = fn (string $field) => Worker::where($field, $no)->exists() && ! Worker::ofPerson($this->worker)->where($field, $no)->exists()
            && ! ($field === 'passport_no' && ($this->numberChoices['passport'] ?? null) !== 'new' && ($this->numberChanges()['passport'] ?? null) === $no && $this->worker->missedOldRecords($no)->isNotEmpty());

        return match ($type) {
            'permit' => match (true) {
                $no === '' => 'Enter the permit no. on this PLKS.',
                ! preg_match(Worker::PERMIT_NO_PATTERN, $no) => Worker::PERMIT_NO_MESSAGE,
                $takenByAnother('permit_no') => 'Another worker has this permit no.',
                default => null,
            },
            'passport' => match (true) {
                $no === '' => 'Enter the passport no.',
                strlen($no) > 20 => 'The passport no. must not be longer than 20 characters.',
                $takenByAnother('passport_no') => 'Another worker has this passport no.',
                default => null,
            },
            'police_report' => $no === '' ? 'Enter the report no.' : null,
            default => null,
        };
    }

    /**
     * The worker's numbers this upload changes, by type (passport, permit): the last PLKS and passport in it, when their
     * no. isn't the worker's. One already on an earlier document of theirs, or among their old and past ones (a rescan of
     * an old PLKS or passport), changes nothing, whichever of their records it is on, if they came back.
     *
     * @return array<string, string>
     */
    private function numberChanges(): array
    {
        $changes = [];
        $records = Worker::ofPerson($this->worker)->get(['id', 'passport_no', 'old_passport_no', 'permit_no']);
        $ids = $records->modelKeys();
        foreach (WorkerDocument::FILE_NO_FIELDS as $type => $field) {
            $no = collect($this->uploads)->where('type', $type)->map(fn (array $row) => self::fileNo($row))->filter()->last();
            if (! $no) {
                continue;
            }
            $onFile = $records->pluck($field)->merge(WorkerDocument::whereIn('worker_id', $ids)->where('type', $type)->pluck('file_no'))->merge($type === 'passport'
                ? WorkerPastPassport::whereIn('worker_id', $ids)->pluck('passport_no')->merge($records->pluck('old_passport_no'))
                : WorkerPastPermit::whereIn('worker_id', $ids)->pluck('permit_no'));

            if (! $onFile->containsStrict($no)) {
                $changes[$type] = $no;
            }
        }

        return $changes;
    }

    /**
     * The numbers changed whose kind staff must say (numberChoices): those replacing a no. on record. One where the
     * worker has none is simply filled in.
     *
     * @return array<string, string>
     */
    private function numbersToChoose(): array
    {
        return array_filter($this->numberChanges(), fn (string $type) => $this->worker->{WorkerDocument::FILE_NO_FIELDS[$type]} !== null, ARRAY_FILTER_USE_KEY);
    }

    /** Rules for the numbers changed: what each is, and a new one's expiry (and a new passport's place of issue and reason). */
    private function numberRules(): array
    {
        $toChoose = $this->numbersToChoose();
        $isNew = fn (string $type) => isset($toChoose[$type]) && ($this->numberChoices[$type] ?? null) === 'new';
        $lastPermit = $this->worker->permit_expires_at;

        return [
            ...collect($toChoose)->mapWithKeys(fn (string $no, string $type) => ["numberChoices.{$type}" => ['required', Rule::in(['new', 'correction'])]])->all(),
            ...$isNew('passport') ? [
                'newDetails.passport.issue_place' => ['nullable', 'string', 'max:120'],
                'newDetails.passport.expires_at' => ['required', 'date', 'after:today'],
                'newDetails.passport.reason' => ['nullable', 'string', 'max:120'],
            ] : [],
            ...$isNew('permit') ? [
                'newDetails.permit.expires_at' => ['required', 'date', ...($lastPermit ? ['after:'.$lastPermit->toDateString()] : []),
                    'before_or_equal:'.Worker::latestPermitExpiry($lastPermit)->toDateString()],
            ] : [],
        ];
    }

    /**
     * The worker's fields the numbers changed set, as [corrections, replacements]. A new passport or permit replaces the
     * one now, with its details, and a new passport moves the one now to Old passport no.; a mistake put right, or a no.
     * where there was none, is corrected in place.
     *
     * @param  array<string, string>  $changes  numberChanges()
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function numberUpdates(array $changes): array
    {
        $corrections = $replacements = [];
        foreach ($changes as $type => $no) {
            $field = WorkerDocument::FILE_NO_FIELDS[$type];
            if ($this->worker->{$field} === null || ($this->numberChoices[$type] ?? null) !== 'new') {
                $corrections[$field] = $no;
            } elseif ($type === 'passport') {
                $replacements += ['passport_no' => $no, 'old_passport_no' => $this->worker->passport_no,
                    'passport_issue_place' => trim($this->newDetails['passport']['issue_place']) ?: null, 'passport_expires_at' => $this->newDetails['passport']['expires_at']];
            } else {
                $replacements += ['permit_no' => $no, 'permit_expires_at' => $this->newDetails['permit']['expires_at']];
            }
        }

        return [$corrections, $replacements];
    }

    public function render()
    {
        return view('livewire.labour.upload-worker-documents', [
            'counts' => $this->worker->documents()->toBase()->selectRaw('type, count(*) as total')->groupBy('type')->pluck('total', 'type'),
            'toChoose' => $this->files ? $this->numbersToChoose() : [],
        ])->title('Upload Documents · '.$this->worker->name);
    }
}
