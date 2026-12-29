<?php

namespace App\Livewire\Vdr\Candidates;

use App\Livewire\Concerns\SearchesContractors;
use App\Models\Contractor;
use App\Models\Recruiter;
use App\Models\VdrBiodata;
use App\Models\Worker;
use Carbon\CarbonInterface;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * VDR > Candidates > Add candidate (/vdr/candidates/create), or changing one (/vdr/candidates/{candidate}/edit) until
 * the batch they are in is received. In a draft batch, its copy of them follows, and their country, biodata and
 * contractor stay as the batch needs them (VdrBiodata::FIXED_IN_BATCH). VdrBiodata has the rules, shared with the upload.
 */
#[Layout('layouts.app')]
class Form extends Component
{
    use SearchesContractors;

    /** The candidate being changed, or null for a new one. */
    #[Locked]
    public ?int $editingId = null;

    /** @var array<string, ?string> their details by column (VdrBiodata::LABELS), dates as Y-m-d */
    public array $form = [];

    /** What is typed in the contractor picker. */
    public string $contractorSearch = '';

    public function mount(?VdrBiodata $candidate = null): void
    {
        if (! $candidate?->exists) {
            $this->form = ['received_at' => today()->toDateString()] + array_fill_keys(array_keys(VdrBiodata::LABELS), '');

            return;
        }

        abort_if((bool) $why = $candidate->lockedBecause(), 403, (string) $why);
        $this->editingId = $candidate->id;
        foreach (array_keys(VdrBiodata::LABELS) as $column) {
            $value = $candidate->{$column};
            $this->form[$column] = $value instanceof CarbonInterface ? $value->toDateString() : (string) $value;
        }
    }

    #[Computed]
    public function editing(): ?VdrBiodata
    {
        return $this->editingId ? VdrBiodata::with('batchWorker.batch')->findOrFail($this->editingId) : null;
    }

    /** @return Collection<int, Contractor> active ones, and the candidate's own */
    #[Computed]
    public function contractorOptions(): Collection
    {
        $own = $this->editing?->contractor_id;

        return $this->contractorOptionsFor(
            Contractor::where(fn ($q) => $q->where('status', 'active')->when($own, fn ($q) => $q->orWhere('contractors.id', $own))),
            $this->contractorSearch, (string) ($this->form['contractor_id'] ?? ''));
    }

    /** @return Collection<int, Recruiter> by name: shown ones, and the candidate's own */
    #[Computed]
    public function recruiterOptions(): Collection
    {
        return Recruiter::where('is_active', true)->orWhere('id', $this->editing?->recruiter_id)->orderBy('name')->get();
    }

    /** The worker who had the passport no. typed, no longer active in Labour: the candidate is coming back. */
    #[Computed]
    public function formerWorker(): ?Worker
    {
        return VdrBiodata::formerWorker(VdrBiodata::cleaned($this->form)['passport_no']);
    }

    /** Save the new candidate, or the changes, and go back to the list. */
    public function submit()
    {
        $candidate = $this->editing;
        // In a draft batch, what the batch needs stays as it is, whatever was sent
        if ($candidate?->batchWorker) {
            $this->form = [...$this->form, ...array_map(strval(...), $candidate->only(VdrBiodata::FIXED_IN_BATCH))];
        }
        $details = VdrBiodata::cleaned($this->form);
        $this->form = array_map(strval(...), $details);

        $of = fn (array $byColumn): array => collect($byColumn)->mapWithKeys(fn (mixed $value, string $column) => ["form.{$column}" => $value])->all();
        $this->validate($of(VdrBiodata::rules($details, $candidate)), $of(VdrBiodata::messages()), $of(array_map(lcfirst(...), VdrBiodata::LABELS)));

        if ($candidate) {
            if ($why = $candidate->changeDetails($details, auth()->user())) {
                $this->addError('form', $why);

                return null;
            }
        } else {
            $candidate = VdrBiodata::register($details);
        }

        $former = VdrBiodata::formerWorker($candidate->passport_no);
        session()->flash('toast', "Candidate {$candidate->name} ({$candidate->reference_no}) ".($this->editingId ? 'saved' : 'added').'.'
            .($former ? " Their passport no. was in Labour before: {$former->name}, {$former->substatusLabel()}." : ''));

        return $this->redirect(route('vdr.candidates.index'), navigate: true);
    }

    public function render(): View
    {
        $editing = $this->editing;

        return view('livewire.vdr.candidates.form', ['labels' => VdrBiodata::LABELS])
            ->title($editing ? 'Edit Candidate '.$editing->name : 'Add Candidate');
    }
}
