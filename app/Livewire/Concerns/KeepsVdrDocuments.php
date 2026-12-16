<?php

namespace App\Livewire\Concerns;

use App\Models\ActivityLog;
use App\Models\VdrBatch;
use App\Models\VdrDocument;
use App\Models\VdrLog;
use App\Models\VdrWorkorder;
use Flux\Flux;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\WithFileUploads;

/**
 * The documents on a VDR workorder or batch page (the legacy "List of workorder / batch documents"): staff
 * upload several files at once, each with an optional note of what it is, and download or delete them. Uploads
 * and deletions go in the tracking log. See the vdr.partials.documents view.
 */
trait KeepsVdrDocuments
{
    use WithFileUploads;

    public const MAX_UPLOADS = 10;

    /** Files just chosen in the upload modal (moved into $files). */
    public $incoming = [];

    public array $files = [];

    /** @var list<string> what each file in is (optional) */
    public array $fileNotes = [];

    /** Document waiting for "Delete" to be confirmed. */
    public ?int $deletingDocumentId = null;

    /** Whose documents: the workorder's own, or a batch's. */
    abstract protected function documentOwner(): VdrWorkorder|VdrBatch;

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
            $this->files[] = $file;
            $this->fileNotes[] = '';
        }

        $this->reset('incoming');
    }

    public function dropFile(int $index): void
    {
        unset($this->files[$index], $this->fileNotes[$index]);
        $this->files = array_values($this->files);
        $this->fileNotes = array_values($this->fileNotes);
    }

    public function resetFiles(): void
    {
        $this->reset('incoming', 'files', 'fileNotes');
        $this->resetValidation();
    }

    public function uploadDocuments(): void
    {
        $this->refuseIfDocumentsLocked();
        $this->validate([
            'files' => ['required', 'array', 'max:'.self::MAX_UPLOADS],
            'files.*' => ['file', 'mimes:pdf,jpg,jpeg,png,webp,doc,docx,xls,xlsx', 'max:10240'],
            'fileNotes.*' => ['nullable', 'string', 'max:200'],
        ], ['files.required' => 'Choose at least one file.'], ['files.*' => 'file', 'fileNotes.*' => 'description']);

        $owner = $this->documentOwner();
        $names = [];

        DB::transaction(function () use ($owner, &$names) {
            foreach ($this->files as $i => $file) {
                $document = VdrDocument::create([
                    'vdr_workorder_id' => $owner instanceof VdrBatch ? $owner->vdr_workorder_id : $owner->id,
                    'vdr_batch_id' => $owner instanceof VdrBatch ? $owner->id : null,
                    'file_name' => $file->getClientOriginalName(),
                    'description' => trim((string) ($this->fileNotes[$i] ?? '')) ?: null,
                    'size' => $file->getSize(),
                    'path' => $file->store('vdr-documents/'.($owner instanceof VdrBatch ? $owner->vdr_workorder_id.'/batch-'.$owner->id : $owner->id)),
                    'uploaded_by' => auth()->user()->name,
                    'uploaded_at' => now(),
                ]);
                $names[] = $document->file_name;
            }
            $count = count($names);
            VdrLog::event($owner, "{$count} ".str('document')->plural($count).' uploaded: '.implode(', ', $names).'.', auth()->user()->name);
        });

        $this->resetFiles();
        Flux::modal('vdr-documents-upload')->close();
        Flux::toast(variant: 'success', text: count($names).' '.str('document')->plural(count($names)).' uploaded.');
    }

    public function downloadDocument(int $id)
    {
        $document = $this->ownDocuments()->findOrFail($id);

        // Prototype sample documents have no file behind them.
        abort_unless($document->path && Storage::exists($document->path), 404);
        ActivityLog::recordDownload('downloaded', "Document: {$document->file_name}", $document);

        return Storage::download($document->path, $document->file_name);
    }

    public function confirmDeleteDocument(int $id): void
    {
        $this->refuseIfDocumentsLocked();
        $this->deletingDocumentId = $this->ownDocuments()->findOrFail($id)->id;
        Flux::modal('vdr-documents-delete')->show();
    }

    public function deleteDocument(): void
    {
        $this->refuseIfDocumentsLocked();
        $document = $this->ownDocuments()->findOrFail($this->deletingDocumentId);
        if ($document->path) {
            Storage::delete($document->path);
        }
        $document->delete();
        VdrLog::event($this->documentOwner(), "Document deleted: {$document->file_name}.", auth()->user()->name);

        $this->reset('deletingDocumentId');
        Flux::modal('vdr-documents-delete')->close();
        Flux::toast(text: "{$document->file_name} deleted.");
    }

    private function ownDocuments(): HasMany
    {
        return $this->documentOwner()->documents();
    }

    /** A batch marked as done is locked: no documents added or deleted (CanBeMarkedDone). */
    private function refuseIfDocumentsLocked(): void
    {
        $owner = $this->documentOwner();
        if ($owner instanceof VdrBatch) {
            $owner->ensureNotDone();
        }
    }
}
