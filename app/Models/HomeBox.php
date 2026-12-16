<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * How one of Home's boxes looks (App\Support\Menu::boxes), kept in Configuration > Home > Boxes, by its menu key:
 * its place among its section's boxes, the number key that opens it, and its photo with the point kept in view
 * when a box crops it. A box with no photo is the teal box.
 *
 * "photo" is a path under public/: images/boxes/<key>.jpg for the one that ships with SKIM (its original),
 * storage/home-boxes/... for one uploaded in Configuration (the public disk, served through the storage link).
 */
class HomeBox extends Model
{
    /** Where uploaded photos go on the public disk. */
    public const UPLOAD_FOLDER = 'home-boxes';

    /** The point kept in view for each original photo (CSS background-position). */
    public const ORIGINAL_FOCUS = [
        'dashboard' => '40% 45%',
        'contractor' => '50% 30%',
        'labour' => '74% 30%',
        'local-transfer' => '52% 55%',
        'vdr' => '45% 50%',
        'g1g3' => '55% 45%',
        'renewal' => '66% 35%',
        'finance' => '45% 65%',
        'report' => '76% 35%',
        'configuration' => '38% 35%',
        'activity-logs' => '50% 55%',
        'users' => '55% 72%',
    ];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['sort_order' => 'integer', 'shortcut' => 'integer'];
    }

    /** In the order Super Admin set. */
    public function scopeOrdered(Builder $query): void
    {
        $query->orderBy('sort_order')->orderBy('id');
    }

    /** The photo that ships with SKIM for this box (public/images/boxes), or null when there is none. */
    public function originalPhoto(): ?string
    {
        $path = "images/boxes/{$this->key}.jpg";

        return is_file(public_path($path)) ? $path : null;
    }

    public function hasOriginalPhoto(): bool
    {
        return $this->photo !== null && $this->photo === $this->originalPhoto();
    }

    /** The photo's URL, with "?v=" from its file so browsers fetch it again once it is replaced, or null. */
    public function photoUrl(): ?string
    {
        if (! $this->photo || ! is_file($file = public_path($this->photo))) {
            return null;
        }

        return asset($this->photo).'?v='.filemtime($file);
    }

    public function focus(): string
    {
        return $this->photo_focus ?: '50% 50%';
    }

    /** @return array{url: string, focus: string}|null the photo as a box shows it, or null for the teal box */
    public function boxPhoto(): ?array
    {
        return ($url = $this->photoUrl()) ? ['url' => $url, 'focus' => $this->focus()] : null;
    }

    /** Saves a new photo on the public disk in place of the current one (an uploaded one is deleted). */
    public function replacePhoto(UploadedFile $file): void
    {
        $this->deleteUploadedPhoto();
        $this->photo = 'storage/'.$file->store(self::UPLOAD_FOLDER, 'public');
    }

    /** Back to the photo that ships with SKIM, and its point kept in view. */
    public function useOriginalPhoto(): void
    {
        $this->deleteUploadedPhoto();
        $this->photo = $this->originalPhoto();
        $this->photo_focus = self::ORIGINAL_FOCUS[$this->key] ?? null;
    }

    /** No photo: the teal box. */
    public function removePhoto(): void
    {
        $this->deleteUploadedPhoto();
        $this->photo = null;
    }

    /** Deletes the photo file if it was uploaded; the ones that ship with SKIM stay. */
    public function deleteUploadedPhoto(): void
    {
        if ($this->photo && str_starts_with($this->photo, 'storage/')) {
            Storage::disk('public')->delete(Str::after($this->photo, 'storage/'));
        }
    }
}
