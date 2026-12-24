<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\UploadedFile;

/**
 * A document uploaded to a renewal, PLKS or outsource (its Documents tab): for the renewal only, or for some of its
 * workers too. Asked for each file as it is uploaded (the user, 23 Dec 2026). One for workers is on each one's record
 * as well, as a document of the type chosen sharing this file, as a police report's is (putOnRecordOf()). Staff delete
 * only what they uploaded; a Super Admin deletes any. Deleting it keeps the workers' documents, and so the file while
 * they use it.
 */
class RenewalDocument extends Model
{
    protected $guarded = [];

    /** Files a worker's record takes (WorkerDocument), by extension: the others are for the renewal only. */
    public const WORKER_FILE_TYPES = ['pdf', 'jpg', 'jpeg', 'png', 'webp'];

    protected function casts(): array
    {
        return ['uploaded_at' => 'datetime'];
    }

    public function permitRenewal(): BelongsTo
    {
        return $this->belongsTo(PermitRenewal::class);
    }

    public function outsourceRenewal(): BelongsTo
    {
        return $this->belongsTo(OutsourceRenewal::class);
    }

    /** The renewal it was uploaded to. */
    public function owner(): PermitRenewal|OutsourceRenewal|null
    {
        return $this->permitRenewal ?? $this->outsourceRenewal;
    }

    /** Who uploaded it; null once their user is gone. */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by_id');
    }

    /** The worker documents on the records of the workers it is for, sharing its file. */
    public function workerDocuments(): HasMany
    {
        return $this->hasMany(WorkerDocument::class);
    }

    /** Keep $file on $renewal, under the name it was uploaded with. */
    public static function store(PermitRenewal|OutsourceRenewal $renewal, UploadedFile $file, User $by, ?string $description = null): self
    {
        $folder = ($renewal instanceof PermitRenewal ? 'permit' : 'outsource')."-renewal-documents/{$renewal->id}";

        return $renewal->documents()->create([
            'file_name' => $file->getClientOriginalName(),
            'description' => trim((string) $description) ?: null,
            'size' => $file->getSize(),
            'path' => $file->store($folder),
            'uploaded_by' => $by->name,
            'uploaded_by_id' => $by->id,
            'uploaded_at' => now(),
        ]);
    }

    /**
     * Put it on $worker's record as their next $type document (WorkerDocument::TYPES), named as theirs are
     * (E2087904-PLKS-2.pdf), sharing this file rather than a copy of it.
     */
    public function putOnRecordOf(Worker $worker, string $type, User $by): WorkerDocument
    {
        $sequence = WorkerDocument::nextSequence($worker, $type);

        return $worker->documents()->create([
            'renewal_document_id' => $this->id,
            'type' => $type,
            'sequence' => $sequence,
            'file_name' => WorkerDocument::storedName($worker, $type, $sequence, pathinfo($this->file_name, PATHINFO_EXTENSION)),
            'original_name' => $this->file_name,
            'description' => $this->description ?? 'From '.$this->owner()?->approvalName(),
            'size' => $this->size,
            'path' => $this->path,
            'uploaded_by' => $by->name,
            'uploaded_by_id' => $by->id,
            'uploaded_at' => now(),
        ]);
    }

    /** Staff who edit renewals delete only their own uploads; a Super Admin deletes any. */
    public function canBeDeletedBy(User $user): bool
    {
        return $user->isSuperAdmin() || ($user->canEdit('renewal') && $this->uploaded_by_id === $user->id);
    }

    /** Whether a worker's record can take it: a PDF or an image. */
    public static function suitsWorkerRecord(string $fileName): bool
    {
        return in_array(strtolower(pathinfo($fileName, PATHINFO_EXTENSION)), self::WORKER_FILE_TYPES, true);
    }

    public function sizeForHumans(): string
    {
        return $this->size >= 1048576
            ? number_format($this->size / 1048576, 1).' MB'
            : max(1, round($this->size / 1024)).' KB';
    }

    public function extension(): string
    {
        return strtoupper(pathinfo($this->file_name, PATHINFO_EXTENSION));
    }
}
