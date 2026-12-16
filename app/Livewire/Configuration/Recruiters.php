<?php

namespace App\Livewire\Configuration;

use App\Livewire\Concerns\SuperAdminOnly;
use App\Models\Recruiter;
use App\Support\OptionLists;
use Flux\Flux;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Configuration > Labour > Recruiters: the recruitment agencies on workers and VDR biodata. Super Admin add one,
 * correct its name or country, and hide one from a worker's details. Records link to a recruiter, so a rename shows
 * on them all; only one no record has is deleted. The recruitment system may still name a hidden one on new biodata.
 */
class Recruiters extends Component
{
    use SuperAdminOnly;
    use WithPagination;

    public string $search = '';

    /** The recruiter in the form, or null for a new one. */
    public ?int $editingId = null;

    public string $name = '';

    public string $country = '';

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    /** Recruiters by name, with how many workers, biodata and batch workers have each. */
    #[Computed]
    public function recruiters(): LengthAwarePaginator
    {
        $like = '%'.Str::squish($this->search).'%';

        return Recruiter::query()
            ->withCount(['workers', 'biodata', 'batchWorkers'])
            ->when(Str::squish($this->search) !== '', fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->where('name', 'like', $like)
                ->orWhere('country', 'like', $like)))
            ->orderBy('name')
            ->paginate(25);
    }

    #[Computed]
    public function editing(): ?Recruiter
    {
        return $this->editingId ? Recruiter::find($this->editingId) : null;
    }

    /** How many workers, biodata and batch workers have this recruiter (counted by recruiters()). */
    public function timesUsed(Recruiter $recruiter): int
    {
        return $recruiter->workers_count + $recruiter->biodata_count + $recruiter->batch_workers_count;
    }

    public function startNew(): void
    {
        $this->resetForm();
        Flux::modal('recruiter')->show();
    }

    public function startEdit(int $id): void
    {
        $recruiter = Recruiter::findOrFail($id);

        $this->resetForm();
        $this->editingId = $recruiter->id;
        $this->name = $recruiter->name;
        $this->country = (string) $recruiter->country;
        Flux::modal('recruiter')->show();
    }

    /** Saves the form. Its country is one of Labour > Nationalities, or the one it has. */
    public function save(): void
    {
        $recruiter = $this->editing ?? new Recruiter;

        $this->name = Str::squish($this->name);

        $this->validate([
            'name' => ['required', 'string', 'max:120', Rule::unique('recruiters', 'name')->ignore($recruiter->id)],
            'country' => ['nullable', Rule::in(OptionLists::values('nationalities', $recruiter->country))],
        ]);

        $isNew = ! $recruiter->exists;
        $recruiter->fill(['name' => $this->name, 'country' => $this->country !== '' ? $this->country : null])->save();

        Flux::modal('recruiter')->close();
        Flux::toast(variant: 'success', text: $isNew ? "Added {$recruiter->name}." : "Saved {$recruiter->name}.");
        $this->resetForm();
        unset($this->recruiters);
    }

    /** Hides a recruiter from a worker's details, or offers it again. */
    public function toggle(int $id): void
    {
        $recruiter = Recruiter::findOrFail($id);
        $recruiter->update(['is_active' => ! $recruiter->is_active]);

        Flux::toast(text: $recruiter->is_active ? "{$recruiter->name} is a choice again." : "{$recruiter->name} is hidden from new choices.");
        unset($this->recruiters);
    }

    /** Deletes a recruiter no record has; otherwise says why and suggests hiding it. */
    public function delete(int $id): void
    {
        $recruiter = Recruiter::withCount(['workers', 'biodata', 'batchWorkers'])->findOrFail($id);
        $used = $this->timesUsed($recruiter);

        if ($used > 0) {
            Flux::toast(variant: 'warning', text: "Can't delete {$recruiter->name}: {$used} ".Str::plural('record', $used).($used === 1 ? ' has' : ' have').' it. Hide it instead.');

            return;
        }

        $recruiter->delete();
        Flux::toast(text: "Deleted {$recruiter->name}.");
        unset($this->recruiters);
    }

    public function resetForm(): void
    {
        $this->reset('editingId', 'name', 'country');
        $this->resetValidation();
        unset($this->editing);
    }

    public function render()
    {
        return view('livewire.configuration.recruiters');
    }
}
