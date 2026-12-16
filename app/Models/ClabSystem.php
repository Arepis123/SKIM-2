<?php

namespace App\Models;

use Database\Factories\ClabSystemFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * One of CLAB's systems on the sign-in page carousel (components/clab-systems), kept in Configuration > Sign-in page.
 * SKIM itself (is_skim) shows its Home boxes; every other system shows a screenshot of its sign-in page.
 *
 * "screenshot" is a path under public/: images/systems/... for those that ship with SKIM, storage/clab-systems/...
 * for one uploaded in Configuration (the public disk, served through the storage link).
 */
class ClabSystem extends Model
{
    /** @use HasFactory<ClabSystemFactory> */
    use HasFactory;

    /** Where uploaded screenshots go on the public disk. */
    public const UPLOAD_FOLDER = 'clab-systems';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_skim' => 'boolean', 'is_visible' => 'boolean', 'sort_order' => 'integer'];
    }

    /** In the order Super Admin set. */
    public function scopeOrdered(Builder $query): void
    {
        $query->orderBy('sort_order')->orderBy('id');
    }

    /**
     * The screenshot's URL, or null when it has none. An uploaded one has a new file name each time; one that ships
     * with SKIM gets "?v=" from its file, so browsers fetch it again once a deploy replaces it.
     */
    public function screenshotUrl(): ?string
    {
        if (! $this->screenshot) {
            return null;
        }

        $file = public_path($this->screenshot);

        return asset($this->screenshot).(is_file($file) ? '?v='.filemtime($file) : '');
    }

    /** Saves a new screenshot on the public disk in place of the current one (an uploaded one is deleted). */
    public function replaceScreenshot(UploadedFile $file): void
    {
        $this->deleteUploadedScreenshot();
        $this->screenshot = 'storage/'.$file->store(self::UPLOAD_FOLDER, 'public');
    }

    /** Deletes the screenshot file if it was uploaded; the ones that ship with SKIM stay. */
    public function deleteUploadedScreenshot(): void
    {
        if ($this->screenshot && str_starts_with($this->screenshot, 'storage/')) {
            Storage::disk('public')->delete(Str::after($this->screenshot, 'storage/'));
        }
    }
}
