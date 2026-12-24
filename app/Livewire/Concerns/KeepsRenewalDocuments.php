<?php

namespace App\Livewire\Concerns;

use App\Models\ActivityLog;
use App\Models\OutsourceRenewal;
use App\Models\OutsourceRenewalLog;
use App\Models\OutsourceRenewalWorker;
use App\Models\PermitRenewal;
use App\Models\PermitRenewalLog;
use App\Models\PermitRenewalWorker;
use App\Models\RenewalDocument;
use App\Models\WorkerDocument;
use Flux\Flux;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\WithFileUploads;

/**
 * A renewal's documents, PLKS or outsource, on its Documents tab: staff upload several files at once, each with an
 * optional note of what it is, and say for each whether it is for this renewal only, or for some of its workers too.
 * Then it goes on their records as well, as the document type chosen (RenewalDocument::putOnRecordOf). They download
 * them, and delete those they uploaded. Uploads and deletions go in the tracking log. Locked once the renewal is marked
 * as done. See the renewals.partials.documents view.
 */
trait KeepsRenewalDocuments
{
    use WithFileUploads;

    public const MAX_UPLOADS = 10;

    /** For each file: this renewal only, or its workers' records too (documentFor()). */
    public const DOCUMENT_FOR = ['renewal', 'workers'];

    /** Files just chosen in the upload modal (moved into $files). */
    public $incoming = [];

    public array $files = [];

    /** @var list<string> what each file is (optional, unless it goes on workers' records as Others) */
    public array $fileNotes = [];

    /** @var list<string> each file's DOCUMENT_FOR value */
    public array $fileFor = [];

    /** @var list<list<string>> each file's renewal worker IDs, when it is for workers too */
    public array $fileWorkers = [];

    /** @var list<string> each file's WorkerDocument::TYPES key on the workers' records, guessed from its name */
    public array $fileTypes = [];

    /** Document waiting for "Delete" to be confirmed. */
    public ?int $deletingDocumentId = null;

    abstract protected function documentRenewal(): PermitRenewal|OutsourceRenewal;

    /** What it is called on screen: a PLKS renewal is the contractor's application; an outsource renewal is CLAB's own. */
    public function documentsOf(): string
    {
        return $this->documentRenewal() instanceof PermitRenewal ? 'application' : 'renewal';
    }

    /** @return array<string, string> each DOCUMENT_FOR value => its label */
    public function documentFor(): array
    {
        return ['renewal' => 'This '.$this->documentsOf().' only', 'workers' => 'Workers\' records too'];
    }

    /** Files chosen: each becomes a row. A file that can't be kept is turned away, so it doesn't hold up the next choice. */
    public function updatedIncoming(): void
    {
        try {
            $this->validate(['incoming.*' => ['file', 'mimes:pdf,jpg,jpeg,png,webp,doc,docx,xls,xlsx', 'max:10240']], [], ['incoming.*' => 'file']);
        } catch (ValidationException $e) {
            $this->reset('incoming');

            throw $e;
        }

        foreach ((array) $this->incoming as $file) {
            if (count($this->files) >= self::MAX_UPLOADS) {
                $this->addError('incoming', 'Up to '.self::MAX_UPLOADS.' files at a time.');
                break;
            }
            [$type, $kind] = WorkerDocument::guess($file->getClientOriginalName());
            $this->files[] = $file;
            $this->fileNotes[] = $kind;
            $this->fileFor[] = 'renewal';
            $this->fileWorkers[] = $this->workersNamedIn($file->getClientOriginalName());
            $this->fileTypes[] = $type;
        }

        $this->reset('incoming');
    }

    public function dropFile(int $index): void
    {
        foreach (['files', 'fileNotes', 'fileFor', 'fileWorkers', 'fileTypes'] as $list) {
            unset($this->{$list}[$index]);
            $this->{$list} = array_values($this->{$list});
        }
    }

    public function resetFiles(): void
    {
        $this->reset('incoming', 'files', 'fileNotes', 'fileFor', 'fileWorkers', 'fileTypes');
        $this->resetValidation();
    }

    public function uploadDocuments(): void
    {
        $renewal = $this->documentRenewal();
        $renewal->ensureNotDone();
        $workers = $renewal->workers()->with('labourWorker')->get()->keyBy('id');

        $this->withValidator(fn ($validator) => $validator->after(function ($validator) {
            foreach ($this->files as $i => $file) {
                if (($this->fileFor[$i] ?? null) !== 'workers') {
                    continue;
                }
                if (! RenewalDocument::suitsWorkerRecord($file->getClientOriginalName())) {
                    $validator->errors()->add("fileFor.{$i}", 'Only a PDF or an image goes on a worker\'s record.');
                } elseif (($this->fileTypes[$i] ?? null) === 'other' && blank($this->fileNotes[$i] ?? null)) {
                    $validator->errors()->add("fileNotes.{$i}", 'Say what it is: it goes on the workers\' records as Others.');
                }
            }
        }))->validate([
            'files' => ['required', 'array', 'max:'.self::MAX_UPLOADS],
            'files.*' => ['file', 'mimes:pdf,jpg,jpeg,png,webp,doc,docx,xls,xlsx', 'max:10240'],
            'fileNotes.*' => ['nullable', 'string', 'max:200'],
            'fileFor.*' => ['required', Rule::in(self::DOCUMENT_FOR)],
            'fileWorkers.*' => ['array', 'required_if:fileFor.*,workers'],
            'fileWorkers.*.*' => [Rule::in($workers->keys()->map(fn (int $id) => (string) $id)->all())],
            'fileTypes.*' => ['required_if:fileFor.*,workers', 'nullable', Rule::in(array_keys(WorkerDocument::TYPES))],
        ], [
            'files.required' => 'Choose at least one file.',
            'fileWorkers.*.required_if' => 'Choose the workers it is for.',
            'fileWorkers.*.*.in' => 'A worker chosen is no longer in the '.$this->documentsOf().'. Close this and try again.',
            'fileTypes.*.required_if' => 'Choose what it is on their records.',
        ], ['files.*' => 'file', 'fileNotes.*' => 'description', 'fileTypes.*' => 'document type']);

        $by = auth()->user();
        $count = count($this->files);
        $forWorkers = 0;

        DB::transaction(function () use ($renewal, $workers, $by, &$forWorkers) {
            $uploaded = [];
            foreach ($this->files as $i => $file) {
                $document = RenewalDocument::store($renewal, $file, $by, $this->fileNotes[$i] ?? null);
                $document->setRelation($renewal instanceof PermitRenewal ? 'permitRenewal' : 'outsourceRenewal', $renewal);
                if ($this->fileFor[$i] !== 'workers') {
                    $uploaded[] = $document->file_name;

                    continue;
                }

                $for = $workers->only(array_map('intval', $this->fileWorkers[$i]))->filter(fn (PermitRenewalWorker|OutsourceRenewalWorker $worker) => $worker->labourWorker)->values();
                foreach ($for as $worker) {
                    $document->putOnRecordOf($worker->labourWorker, $this->fileTypes[$i], $by);
                }
                $forWorkers++;
                $uploaded[] = "{$document->file_name} (on the record of {$for->pluck('name')->join(', ', ' and ')}, as ".WorkerDocument::TYPES[$this->fileTypes[$i]]['label'].')';
            }
            $this->logDocuments(count($uploaded).' '.str('document')->plural(count($uploaded)).' uploaded: '.implode(', ', $uploaded).'.');
        });

        $this->resetFiles();
        Flux::modal('renewal-documents-upload')->close();
        Flux::toast(variant: 'success', text: $count.' '.str('document')->plural($count).' uploaded.'
            .($forWorkers ? ' '.($forWorkers === $count ? ($count === 1 ? 'It is' : 'They are') : $forWorkers.' are').' on the workers\' records too.' : ''));
    }

    public function downloadDocument(int $id)
    {
        $document = $this->documentRenewal()->documents()->findOrFail($id);
        abort_unless($document->path && Storage::exists($document->path), 404);
        ActivityLog::recordDownload('downloaded', "Document: {$document->file_name}", $document);

        return Storage::download($document->path, $document->file_name);
    }

    public function confirmDeleteDocument(int $id): void
    {
        $this->documentRenewal()->ensureNotDone();
        $document = $this->documentRenewal()->documents()->findOrFail($id);
        abort_unless($document->canBeDeletedBy(auth()->user()), 403);

        $this->deletingDocumentId = $document->id;
        Flux::modal('renewal-documents-delete')->show();
    }

    /** Off the renewal; the workers' records keep theirs, and so the file while they use it. */
    public function deleteDocument(): void
    {
        $this->documentRenewal()->ensureNotDone();
        $document = $this->documentRenewal()->documents()->with('workerDocuments.worker')->findOrFail($this->deletingDocumentId);
        abort_unless($document->canBeDeletedBy(auth()->user()), 403);

        $kept = $document->workerDocuments->pluck('worker.name')->filter()->unique();
        if ($document->path && $document->workerDocuments->isEmpty()) {
            Storage::delete($document->path);
        }
        $document->delete();
        $this->logDocuments("Document deleted: {$document->file_name}.".($kept->isNotEmpty() ? " It stays on the record of {$kept->join(', ', ' and ')}." : ''));

        $this->reset('deletingDocumentId');
        Flux::modal('renewal-documents-delete')->close();
        Flux::toast(text: "{$document->file_name} deleted.");
    }

    /** On the renewal's tracking log, by whoever is signed in. */
    private function logDocuments(string $remarks): void
    {
        $renewal = $this->documentRenewal();
        $renewal instanceof PermitRenewal
            ? PermitRenewalLog::event($renewal, $remarks, auth()->user()->name)
            : OutsourceRenewalLog::event($renewal, $remarks, auth()->user()->name);
    }

    /**
     * The workers a file is likely for: one whose passport no. is in its name, or the only worker in the renewal.
     *
     * @return list<string> renewal worker IDs
     */
    private function workersNamedIn(string $fileName): array
    {
        $workers = $this->documentRenewal()->workers;
        $name = strtoupper($fileName);
        $named = $workers->count() === 1 ? $workers : $workers->filter(fn (PermitRenewalWorker|OutsourceRenewalWorker $worker) => collect([$worker->passport_no, $worker->new_passport_no])
            ->filter()->contains(fn (string $passport) => str_contains($name, strtoupper($passport))));

        return $named->pluck('id')->map(fn (int $id) => (string) $id)->values()->all();
    }
}
