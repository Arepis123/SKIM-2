<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

/**
 * A document on file for a worker. Every version is kept: a work permit (PLKS) for each year, each
 * passport, and a new photo with every permit renewal. Versions are numbered per type (PLKS-1, PLKS-2…)
 * and stored under a name built from the passport no., e.g. E2087904-PLKS-2.pdf.
 * Staff delete only what they uploaded; a Super Admin deletes any (canBeDeletedBy).
 */
class WorkerDocument extends Model
{
    protected $guarded = [];

    /**
     * Document types, in the order they are listed: label, the code used in stored file names, and
     * whether a newer upload replaces the older one as current (older versions are kept as history).
     * Placeholder list until CLAB confirms it.
     */
    public const TYPES = [
        'photo' => ['label' => 'Photo', 'code' => 'PHOTO', 'renews' => true],
        'permit' => ['label' => 'Work permit (PLKS)', 'code' => 'PLKS', 'renews' => true],
        'passport' => ['label' => 'Passport', 'code' => 'PASS', 'renews' => true],
        'contract' => ['label' => 'Employment contract', 'code' => 'CONTRACT', 'renews' => true],
        'medical' => ['label' => 'Medical (FOMEMA)', 'code' => 'FOMEMA', 'renews' => true],
        'entry' => ['label' => 'Entry record', 'code' => 'ENTRY', 'renews' => false],
        'green_card' => ['label' => 'CIDB Green Card', 'code' => 'GC', 'renews' => true],
        'skill' => ['label' => 'Skill certificate (SKK)', 'code' => 'SKK', 'renews' => false],
        'police_report' => ['label' => 'Police report', 'code' => 'POLICE', 'renews' => false],
        'other' => ['label' => 'Others', 'code' => 'DOC', 'renews' => false],
    ];

    /**
     * Documents filed under Others, suggested when specifying one (staff may still type another).
     * Confirmed by CLAB (7 Dec 2026); Visa as on the legacy system. A police report has its own type.
     */
    public const OTHER_KINDS = ['Visa', 'Death Certificate', 'Cancel Permit'];

    /** Types that carry a document number, with the hint shown when entering it. */
    public const FILE_NO_HINTS = ['permit' => 'EP + 18 characters', 'passport' => 'Passport no.', 'police_report' => 'Report no.'];

    /** Types whose document number is also the worker's, and the worker field it defaults to. */
    public const FILE_NO_FIELDS = ['passport' => 'passport_no', 'permit' => 'permit_no'];

    protected function casts(): array
    {
        return ['uploaded_at' => 'datetime'];
    }

    public function worker(): BelongsTo
    {
        return $this->belongsTo(Worker::class);
    }

    /** Who uploaded it; null for one from before uploads were linked to users, or whose user is gone. */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by_id');
    }

    /** Staff who edit Labour delete only their own uploads; a Super Admin deletes any. */
    public function canBeDeletedBy(User $user): bool
    {
        return $user->isSuperAdmin() || ($user->canEdit('labour') && $this->uploaded_by_id === $user->id);
    }

    /** The police report this document links to: one file shared by every worker named in it. */
    public function policeReport(): BelongsTo
    {
        return $this->belongsTo(PoliceReport::class);
    }

    /** The renewal document it was put on the worker's record from, sharing its file; null once that is deleted. */
    public function renewalDocument(): BelongsTo
    {
        return $this->belongsTo(RenewalDocument::class);
    }

    /**
     * Whether another document still uses this one's file: a police report naming several workers, or a renewal's
     * document for several workers, or kept on the renewal.
     */
    public function fileIsShared(): bool
    {
        return $this->path !== null && (static::where('path', $this->path)->whereKeyNot($this->id)->exists()
            || RenewalDocument::where('path', $this->path)->exists());
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->type]['label'] ?? ucfirst($this->type);
    }

    /** "PLKS-2", as the legacy system lists it. */
    public function code(): string
    {
        return (self::TYPES[$this->type]['code'] ?? 'DOC').'-'.$this->sequence;
    }

    public function isImage(): bool
    {
        return in_array(strtolower(pathinfo($this->file_name, PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png', 'webp'], true);
    }

    /** Files that open in the browser (View), by extension, with the type they are sent as. Others are only downloaded. */
    public const VIEWABLE_TYPES = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];

    /** The type to send the file as when viewed, or null when it only downloads. */
    public function viewableType(): ?string
    {
        return self::VIEWABLE_TYPES[strtolower(pathinfo($this->file_name, PATHINFO_EXTENSION))] ?? null;
    }

    public function sizeForHumans(): string
    {
        return $this->size >= 1048576
            ? number_format($this->size / 1048576, 1).' MB'
            : max(1, round($this->size / 1024)).' KB';
    }

    public static function nextSequence(Worker $worker, string $type): int
    {
        return (int) static::where('worker_id', $worker->id)->where('type', $type)->max('sequence') + 1;
    }

    /** Store a file as the worker's next version of its type, named like E2087904-PLKS-2.pdf. */
    public static function store(Worker $worker, UploadedFile $file, string $type, User $by, ?string $fileNo = null, ?string $description = null): self
    {
        $sequence = self::nextSequence($worker, $type);
        $name = self::storedName($worker, $type, $sequence, $file->getClientOriginalExtension() ?: (string) $file->extension());

        return $worker->documents()->create([
            'type' => $type,
            'sequence' => $sequence,
            'file_name' => $name,
            'original_name' => $file->getClientOriginalName(),
            'file_no' => strtoupper(trim((string) $fileNo)) ?: null,
            'description' => trim((string) $description) ?: null,
            'size' => $file->getSize(),
            'path' => $file->storeAs("worker-documents/{$worker->id}", $name),
            'uploaded_by' => $by->name,
            'uploaded_by_id' => $by->id,
            'uploaded_at' => now(),
        ]);
    }

    /** Stored file name: passport no., type code and version, e.g. E2087904-PLKS-2.pdf. */
    public static function storedName(Worker $worker, string $type, int $sequence, string $extension): string
    {
        return $worker->passport_no.'-'.(self::TYPES[$type]['code'] ?? 'DOC').'-'.$sequence.'.'.strtolower($extension);
    }

    /**
     * Best guess at a file's type, and for Others what it is, from the file name
     * (staff can change both before uploading).
     *
     * @return array{0: string, 1: string}
     */
    public static function guess(string $fileName): array
    {
        $name = Str::upper($fileName);
        $type = self::guessType($fileName);
        $other = $type === 'police_report' ? null : match (true) {
            Str::contains($name, 'VISA') => 'Visa',
            Str::contains($name, ['DEATH', 'KEMATIAN']) => 'Death Certificate',
            Str::contains($name, 'CANCEL') => 'Cancel Permit',
            default => null,
        };

        return $other ? ['other', $other] : [$type, ''];
    }

    public static function guessType(string $fileName): string
    {
        $name = Str::upper($fileName);
        $image = in_array(strtolower(pathinfo($fileName, PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png', 'webp'], true);

        return match (true) {
            Str::contains($name, ['POLICE', 'POLIS']) => 'police_report',
            Str::contains($name, ['PLKS', 'PERMIT']) => 'permit',
            Str::contains($name, ['PASS']) => 'passport',
            Str::contains($name, ['CONTRACT', 'KONTRAK']) => 'contract',
            Str::contains($name, ['FOMEMA', 'MEDICAL']) => 'medical',
            Str::contains($name, ['ENTRY']) => 'entry',
            Str::contains($name, ['GREEN', 'CIDB']) => 'green_card',
            Str::contains($name, ['SKK', 'SCC']) => 'skill',
            Str::contains($name, ['PHOTO', 'GAMBAR']) || $image => 'photo',
            default => 'other',
        };
    }
}
