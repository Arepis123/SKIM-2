<?php

namespace App\Livewire\Labour;

use App\Models\Worker;
use App\Models\WorkerDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Labour > All labours > Labour details > Upload documents (/labour/workers/{worker}/documents/upload): several
 * files at once (the legacy "Attach Multiple Files"), each with its type (guessed from the file name), document no.
 * and description. Each is kept as the next version of its type. A new work permit (PLKS) or passport also becomes
 * the worker's current permit no. or passport no.; the previous passport no. is kept as the old passport no.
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

    /** Changing a row's type refills its document no. from the worker's record. */
    public function updatedUploads($value, string $key): void
    {
        [$index, $field] = explode('.', $key);
        if ($field === 'type') {
            $this->uploads[$index]['file_no'] = $this->defaultFileNo($value);
        }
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
    }

    public function resetUploads(): void
    {
        $this->reset('incoming', 'files', 'uploads');
        $this->resetValidation();
    }

    public function submit()
    {
        // A PLKS or passport no. may become the worker's own, so each is checked like the field it updates.
        $this->withValidator(fn ($validator) => $validator->after(function ($validator) {
            foreach ($this->uploads as $i => $row) {
                if ($problem = $this->fileNoProblem($row['type'] ?? '', strtoupper(trim((string) ($row['file_no'] ?? ''))))) {
                    $validator->errors()->add("uploads.{$i}.file_no", $problem);
                }
            }
        }))->validate([
            'files' => ['required', 'array', 'max:'.self::MAX_UPLOADS],
            'uploads.*.type' => ['required', Rule::in(array_keys(WorkerDocument::TYPES))],
            'uploads.*.file_no' => ['nullable', 'string', 'max:40'],
            'uploads.*.description' => ['nullable', 'string', 'max:200', 'required_if:uploads.*.type,other'],
        ], [
            'files.required' => 'Choose at least one file.',
            'uploads.*.description.required_if' => 'Specify what this document is.',
        ], ['uploads.*.type' => 'type', 'uploads.*.file_no' => 'document no.', 'uploads.*.description' => 'description']);

        $changes = $this->numberChanges();
        $count = count($this->files);

        DB::transaction(function () use ($changes) {
            // Numbers first, so a new passport's files are already named after it.
            if ($changes) {
                $this->worker->update($changes);
            }
            foreach ($this->files as $i => $file) {
                $row = $this->uploads[$i];
                WorkerDocument::store($this->worker, $file, $row['type'], auth()->user()->name, $row['file_no'], $row['description']);
            }
        });

        session()->flash('toast', collect([
            $count.' '.str('document')->plural($count).' uploaded.',
            isset($changes['permit_no']) ? "Permit no. updated to {$changes['permit_no']}." : null,
            isset($changes['passport_no']) ? "Passport no. updated to {$changes['passport_no']}; {$changes['old_passport_no']} is now the old passport no." : null,
        ])->filter()->implode(' '));

        return $this->redirect(route('labour.workers.show', ['worker' => $this->worker, 'tab' => 'documents']), navigate: true);
    }

    /** Why a row's document no. can't be used, or null. Only a PLKS, a passport and a police report need one. */
    private function fileNoProblem(string $type, string $no): ?string
    {
        $takenByAnother = fn (string $field) => Worker::where($field, $no)->whereKeyNot($this->worker->id)->exists();

        return match ($type) {
            'permit' => match (true) {
                $no === '' => 'Enter the permit no. on this PLKS.',
                ! preg_match(Worker::PERMIT_NO_PATTERN, $no) => 'The permit no. must start with EP, then 18 letters or digits.',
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
     * The worker's numbers after this upload: the last PLKS and passport in it become current, and the
     * previous passport no. becomes the old one. A number already on an earlier document of this worker
     * (a rescan of an old PLKS or passport) changes nothing.
     */
    private function numberChanges(): array
    {
        $changes = [];
        foreach (WorkerDocument::FILE_NO_FIELDS as $type => $field) {
            $no = collect($this->uploads)->where('type', $type)->map(fn ($row) => strtoupper(trim((string) $row['file_no'])))->filter()->last();
            $onFile = $this->worker->documents()->where('type', $type)->pluck('file_no')
                ->push($type === 'passport' ? $this->worker->old_passport_no : null);

            if ($no && $no !== $this->worker->{$field} && ! $onFile->contains($no)) {
                $changes[$field] = $no;
            }
        }

        if (isset($changes['passport_no'])) {
            $changes['old_passport_no'] = $this->worker->passport_no;
        }

        return $changes;
    }

    public function render()
    {
        return view('livewire.labour.upload-worker-documents', [
            'counts' => $this->worker->documents()->toBase()->selectRaw('type, count(*) as total')->groupBy('type')->pluck('total', 'type'),
        ])->title('Upload documents · '.$this->worker->name);
    }
}
