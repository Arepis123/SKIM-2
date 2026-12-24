<?php

namespace App\Livewire\Configuration;

use App\Livewire\Concerns\SuperAdminOnly;
use App\Models\ActivityLog;
use App\Models\HomeBox;
use App\Models\User;
use App\Support\Menu;
use App\Support\SortOrder;
use Flux\Flux;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * Configuration > Home > Boxes: how Home looks for staff who chose Boxes (Settings > Menu), kept in HomeBox and read by
 * App\Support\Menu::boxes. Super Admin put each section's boxes in order (drag, or Move up and Move down), which also
 * decides which are wide and which narrow; give each box a number key, 1 to 9, or none; and change its picture:
 * upload a photo, go back to the one SKIM came with, or have the teal box, and choose the point kept in view.
 */
class HomeBoxes extends Component
{
    use SuperAdminOnly;
    use WithFileUploads;

    /** The pictures a box can have once saved: its photo as it is, the upload, SKIM's original photo, or none (teal). */
    private const BACKGROUNDS = ['current', 'upload', 'original', 'none'];

    /** @var array<int|string, string> each box's number key by its id, '' for none: its row's select */
    public array $shortcuts = [];

    /** Mosaic preview: Home as Staff or Management with every module see it (Management also have the Dashboard), or as Super Admin do. */
    public string $previewAs = 'staff';

    /** The box in the photo dialog. */
    #[Locked]
    public ?int $photoBoxId = null;

    /** What the box shows once saved: one of BACKGROUNDS. */
    public string $background = 'current';

    /** @var ?TemporaryUploadedFile */
    public $upload = null;

    /** The point kept in view when a box crops the photo, in percent across and down (CSS background-position). */
    public int $focusX = 50;

    public int $focusY = 50;

    public function mount(): void
    {
        $this->fillShortcuts();
    }

    /**
     * Each section's boxes in order, each with its settings (a module added to the menu since gets them, last, which
     * is SKIM's doing, not a change anyone made: left out of the Activity Logs).
     *
     * @return array<string, list<array{key: string, label: string, icon: string, onlyFor: ?string, box: HomeBox}>>
     */
    #[Computed]
    public function sections(): array
    {
        $boxes = HomeBox::all()->keyBy('key');

        return array_map(fn (array $items): array => array_map(fn (array $item): array => $item + [
            'box' => $boxes[$item['key']] ??= ActivityLog::withoutRecording(fn (): HomeBox => HomeBox::create([
                'key' => $item['key'],
                'sort_order' => (int) HomeBox::max('sort_order') + 1,
                'photo' => (new HomeBox(['key' => $item['key']]))->originalPhoto(),
            ])),
        ], $items), Menu::boxSections());
    }

    /** @return array{group: null, sections: list<array{heading: string, items: list<array<string, mixed>>}>} Home's boxes as one of them sees them */
    #[Computed]
    public function preview(): array
    {
        $role = match ($this->previewAs) {
            'super-admin' => User::ROLE_SUPER_ADMIN,
            'management' => User::ROLE_MANAGEMENT,
            default => User::ROLE_STAFF,
        };

        return Menu::boxes(new User(['role' => $role, 'modules' => array_keys(User::MODULES)]));
    }

    #[Computed]
    public function photoBox(): ?HomeBox
    {
        return $this->photoBoxId ? HomeBox::find($this->photoBoxId) : null;
    }

    /** A box's name, as its section lists it. */
    private function label(HomeBox $box): string
    {
        return $this->item($box)['label'] ?? $box->key;
    }

    /** @return array{key: string, label: string, icon: string, onlyFor: ?string, box: HomeBox}|null the box as its section lists it */
    private function item(HomeBox $box): ?array
    {
        return collect($this->sections)->flatten(1)->firstWhere('key', $box->key);
    }

    /** Puts a box at a new place among its section's boxes, counted from 0: dragged there (wire:sort), or Move up and Move down. */
    public function move(int $id, int $position): void
    {
        $box = HomeBox::findOrFail($id);
        $section = collect($this->sections)->first(fn (array $items): bool => in_array($box->key, array_column($items, 'key'), true));

        abort_if($section === null, 404);

        SortOrder::move(HomeBox::ordered()->whereIn('key', array_column($section, 'key')), $box->id, $position);
        unset($this->sections, $this->preview);
    }

    /**
     * A box's number key, chosen in its row. A number another box has moves here, and that box takes this one's
     * old number (or none). The Activity Logs get each box's number before and after, not the steps around the
     * one-box-per-number rule.
     */
    public function updatedShortcuts(?string $value, int|string $id): void
    {
        $box = HomeBox::findOrFail((int) $id);

        $this->validate(["shortcuts.{$id}" => ['nullable', 'integer', 'between:1,9']], [], ["shortcuts.{$id}" => 'number key']);

        $number = filled($value) ? (int) $value : null;
        $previous = $box->shortcut;

        if ($number === $previous) {
            return;
        }

        $other = $number ? HomeBox::where('shortcut', $number)->whereKeyNot($box->id)->first() : null;

        // One box per number (a unique column): free this box's number, give it to the other, then take the other's
        DB::transaction(function () use ($box, $other, $number, $previous): void {
            ActivityLog::withoutRecording(function () use ($box, $other, $number, $previous): void {
                $box->update(['shortcut' => null]);
                $other?->update(['shortcut' => $previous]);
                $box->update(['shortcut' => $number]);
            });

            ActivityLog::recordFieldChange($box, 'shortcut', $previous === null ? null : (string) $previous, $number === null ? null : (string) $number);

            if ($other) {
                ActivityLog::recordFieldChange($other, 'shortcut', (string) $number, $previous === null ? null : (string) $previous);
            }
        });

        $label = $this->label($box);
        $message = $number ? "Press {$number} on Home to open {$label}." : "{$label} has no number key now.";

        if ($other) {
            $message .= ' '.($previous ? $this->label($other)." takes {$previous}." : $this->label($other).' has no number key now.');
        }

        Flux::toast(variant: 'success', text: $message);
        $this->fillShortcuts();
        unset($this->sections, $this->preview);
    }

    public function startPhoto(int $id): void
    {
        $box = HomeBox::findOrFail($id);

        $this->resetPhotoForm();
        $this->photoBoxId = $box->id;
        [$this->focusX, $this->focusY] = self::focusPoint($box->photo_focus);
        Flux::modal('home-box-photo')->show();
    }

    /** A photo chosen: checked at once (one that fails is let go), then shown in the dialog, kept in view from its middle. */
    public function updatedUpload(): void
    {
        try {
            $this->validate(['upload' => self::uploadRules()], [], ['upload' => 'photo']);
        } catch (ValidationException $e) {
            $this->reset('upload');

            throw $e;
        }

        $this->background = 'upload';
        [$this->focusX, $this->focusY] = [50, 50];
    }

    /** Back to the photo SKIM came with for this box, and the point it keeps in view. */
    public function useOriginal(): void
    {
        $this->reset('upload');
        $this->resetValidation('upload');
        $this->background = 'original';
        [$this->focusX, $this->focusY] = self::focusPoint(HomeBox::ORIGINAL_FOCUS[$this->photoBox?->key] ?? null);
    }

    /** No photo: the teal box. */
    public function useTeal(): void
    {
        $this->reset('upload');
        $this->resetValidation('upload');
        $this->background = 'none';
    }

    public function savePhoto(): void
    {
        $box = $this->photoBox ?? abort(404);

        $this->validate([
            'background' => ['required', Rule::in(self::BACKGROUNDS)],
            'upload' => $this->background === 'upload' ? ['required', ...self::uploadRules()] : [],
            'focusX' => ['required', 'integer', 'between:0,100'],
            'focusY' => ['required', 'integer', 'between:0,100'],
        ], [], ['upload' => 'photo']);

        match ($this->background) {
            'upload' => $box->replacePhoto($this->upload),
            'original' => $box->useOriginalPhoto(),
            'none' => $box->removePhoto(),
            'current' => null,
        };

        $box->photo_focus = $box->photo ? "{$this->focusX}% {$this->focusY}%" : null;
        $box->save();

        $label = $this->label($box);
        Flux::modal('home-box-photo')->close();
        Flux::toast(variant: 'success', text: $box->photo ? "Saved {$label}'s photo." : "{$label} is the teal box now.");
        $this->resetPhotoForm();
        unset($this->sections, $this->preview);
    }

    /** The picture the dialog shows: as it will be once saved; null for the teal box. */
    private function previewUrl(): ?string
    {
        $box = $this->photoBox;

        return match ($this->background) {
            'upload' => $this->upload && method_exists($this->upload, 'isPreviewable') && $this->upload->isPreviewable() ? $this->upload->temporaryUrl() : null,
            'original' => ($path = $box?->originalPhoto()) ? asset($path) : null,
            'none' => null,
            default => $box?->photoUrl(),
        };
    }

    public function resetPhotoForm(): void
    {
        $this->reset('photoBoxId', 'background', 'upload', 'focusX', 'focusY');
        $this->resetValidation();
        unset($this->photoBox);
    }

    private function fillShortcuts(): void
    {
        $this->shortcuts = HomeBox::pluck('shortcut', 'id')->map(fn (?int $shortcut): string => (string) $shortcut)->all();
    }

    /** @return list<string> */
    private static function uploadRules(): array
    {
        return ['image', 'mimes:jpg,jpeg,png,webp', 'max:4096'];
    }

    /** @return array{int, int} "74% 30%" as [74, 30]; the middle when there is none */
    private static function focusPoint(?string $focus): array
    {
        return preg_match('/^(\d{1,3})% (\d{1,3})%$/', (string) $focus, $match) ? [min(100, (int) $match[1]), min(100, (int) $match[2])] : [50, 50];
    }

    public function render()
    {
        return view('livewire.configuration.home-boxes', [
            'photoLabel' => $this->photoBox ? $this->label($this->photoBox) : '',
            'photoIcon' => ($this->photoBox ? $this->item($this->photoBox)['icon'] ?? null : null) ?? 'house',
            'photoPreview' => $this->previewUrl(),
        ]);
    }
}
