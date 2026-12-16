<?php

namespace App\Livewire\Configuration;

use App\Livewire\Concerns\SuperAdminOnly;
use App\Models\ClabSystem;
use App\Support\SortOrder;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * Configuration > Sign-in page > CLAB systems: the carousel beside the sign-in form (components/clab-systems).
 * Super Admin put the systems in order (drag, or Move up and Move down), show or hide each, edit its name,
 * description and web address (its "Go to" button there), replace its screenshot, and add or delete a system. SKIM itself shows its Home boxes, so it has no
 * screenshot, and it is never deleted.
 */
class ClabSystems extends Component
{
    use SuperAdminOnly;
    use WithFileUploads;

    /** The system in the form, or null for a new one. */
    public ?int $editingId = null;

    public string $name = '';

    public string $description = '';

    /** Its web address, for the "Go to" button on its slide; blank for no button. */
    public string $url = '';

    /** @var ?TemporaryUploadedFile */
    public $screenshot = null;

    /** @return Collection<int, ClabSystem> */
    #[Computed]
    public function systems(): Collection
    {
        return ClabSystem::ordered()->get();
    }

    #[Computed]
    public function editing(): ?ClabSystem
    {
        return $this->editingId ? ClabSystem::find($this->editingId) : null;
    }

    public function startNew(): void
    {
        $this->resetForm();
        Flux::modal('clab-system')->show();
    }

    public function startEdit(int $id): void
    {
        $system = ClabSystem::findOrFail($id);

        $this->resetForm();
        $this->editingId = $system->id;
        $this->name = $system->name;
        $this->description = $system->description;
        $this->url = (string) $system->url;
        Flux::modal('clab-system')->show();
    }

    /** Saves the form: a new system goes last. Every system but SKIM needs a screenshot. */
    public function save(): void
    {
        $system = $this->editing ?? new ClabSystem;

        $this->name = Str::squish($this->name);
        $this->description = Str::squish($this->description);
        $this->url = trim($this->url);

        $this->validate([
            'name' => ['required', 'string', 'max:60'],
            'description' => ['required', 'string', 'max:200'],
            'url' => ['nullable', 'url:http,https', 'max:255'],
            'screenshot' => [$system->is_skim || $system->screenshot ? 'nullable' : 'required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
        ], ['url.url' => 'Enter the full web address, starting with https://.'], ['url' => 'web address']);

        $system->fill(['name' => $this->name, 'description' => $this->description, 'url' => $system->is_skim || $this->url === '' ? null : $this->url]);

        if (! $system->exists) {
            $system->sort_order = (int) ClabSystem::max('sort_order') + 1;
        }

        if ($this->screenshot && ! $system->is_skim) {
            $system->replaceScreenshot($this->screenshot);
        }

        $isNew = ! $system->exists;
        $system->save();

        Flux::modal('clab-system')->close();
        Flux::toast(variant: 'success', text: $isNew ? "Added {$system->name}. It shows last on the sign-in page." : "Saved {$system->name}.");
        $this->resetForm();
        unset($this->systems);
    }

    /** Shows a system on the sign-in page, or hides it there (it stays here). */
    public function toggle(int $id): void
    {
        $system = ClabSystem::findOrFail($id);
        $system->update(['is_visible' => ! $system->is_visible]);

        Flux::toast(text: $system->is_visible ? "{$system->name} shows on the sign-in page again." : "{$system->name} is hidden from the sign-in page.");
        unset($this->systems);
    }

    public function delete(int $id): void
    {
        $system = ClabSystem::findOrFail($id);

        abort_if($system->is_skim, 403, 'SKIM stays: hide it instead.');

        $system->deleteUploadedScreenshot();
        $system->delete();

        Flux::toast(text: "Deleted {$system->name}.");
        unset($this->systems);
    }

    /** Puts a system at a new place, counted from 0: dragged there (wire:sort), or Move up and Move down. */
    public function move(int $id, int $position): void
    {
        SortOrder::move(ClabSystem::ordered(), $id, $position);
        unset($this->systems);
    }

    public function resetForm(): void
    {
        $this->reset('editingId', 'name', 'description', 'url', 'screenshot');
        $this->resetValidation();
        unset($this->editing);
    }

    public function render()
    {
        return view('livewire.configuration.clab-systems');
    }
}
