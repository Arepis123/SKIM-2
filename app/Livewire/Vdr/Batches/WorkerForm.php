<?php

namespace App\Livewire\Vdr\Batches;

use App\Livewire\Concerns\OpensFromBatch;
use App\Models\Recruiter;
use App\Models\VdrBatch;
use App\Models\VdrBatchWorker;
use App\Models\Worker;
use App\Support\VdrBiodata;
use Carbon\CarbonInterface;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * VDR > Batch > Add worker (/vdr/batches/{batch}/add-worker), or a worker's details changed
 * (/vdr/batches/{batch}/workers/{worker}/edit): legacy's "Add Labour in Batch", for a workorder opened at CLAB's counter.
 * Within the workorder's quota, and only while the batch is a draft: after that it goes back to the batch page.
 * VdrBiodata has the rules, shared with the upload.
 */
class WorkerForm extends Component
{
    use OpensFromBatch;

    /** Kept for the next worker, who is usually applied for alike (saveAndAddAnother()). */
    private const ALIKE = ['biodata_type', 'trade', 'recruiter_id', 'salary'];

    public VdrBatch $batch;

    /** The batch worker being changed, or null for a new one. */
    #[Locked]
    public ?int $editingId = null;

    /** @var array<string, ?string> their details by column (VdrBiodata::LABELS), dates as Y-m-d */
    public array $form = [];

    public function mount(VdrBatch $batch, ?VdrBatchWorker $worker = null): void
    {
        $this->rememberFullPage();
        $this->batch = $batch;
        $this->form = array_fill_keys(array_keys(VdrBiodata::LABELS), '');

        if (! $batch->canChangeWorkers()) {
            $this->backToBatch();

            return;
        }
        if ($worker?->exists) {
            abort_unless($worker->vdr_batch_id === $batch->id, 404);
            $this->editingId = $worker->id;
            $this->form = array_map(fn (mixed $value): string => $value instanceof CarbonInterface ? $value->toDateString() : (string) $value,
                array_replace($this->form, $worker->only(array_keys($this->form))));
        }
    }

    #[Computed]
    public function editing(): ?VdrBatchWorker
    {
        return $this->editingId ? $this->batch->workers()->findOrFail($this->editingId) : null;
    }

    /** @return Collection<int, Recruiter> by name: shown ones, and the worker's own */
    #[Computed]
    public function recruiterOptions(): Collection
    {
        return Recruiter::where('is_active', true)->orWhere('id', $this->editing?->recruiter_id)->orderBy('name')->get();
    }

    /** The worker who had the passport no. typed, no longer active in Labour: they are coming back. */
    #[Computed]
    public function formerWorker(): ?Worker
    {
        return VdrBiodata::formerWorker(VdrBiodata::cleaned($this->form)['passport_no']);
    }

    /** Save the new worker, or the changes, and go back to the batch. */
    public function submit()
    {
        $done = $this->save();

        return $done === null ? null : $this->backToBatch($done);
    }

    /** Save the new worker and stay for the next one, unless they took the last place. */
    public function saveAndAddAnother()
    {
        abort_if($this->editingId !== null, 400);
        $done = $this->save();
        if ($done === null) {
            return null;
        }
        if ($this->batch->workorder->quotaProblem()) {
            return $this->backToBatch($done);
        }

        $this->form = [...array_map(fn (): string => '', $this->form), ...array_intersect_key($this->form, array_flip(self::ALIKE))];
        unset($this->formerWorker);
        Flux::toast(variant: 'success', text: $done);
    }

    /** @return ?string what was done, or null when something is wrong, said on the form */
    private function save(): ?string
    {
        $worker = $this->editing;
        $details = VdrBiodata::cleaned($this->form);
        $this->form = array_map(strval(...), $details);
        $this->resetValidation();

        $of = fn (array $byColumn): array => collect($byColumn)->mapWithKeys(fn (mixed $value, string $column) => ["form.{$column}" => $value])->all();
        $this->validate($of(VdrBiodata::rules($this->batch, $details, $worker)), $of(VdrBiodata::messages($this->batch)), $of(array_map(lcfirst(...), VdrBiodata::LABELS)));

        $by = auth()->user();
        $problem = $worker ? $this->batch->changeWorker($by, $worker, $details) : $this->batch->addWorkers($by, [$details])[0];
        if ($problem !== null) {
            $this->addError('form', $problem);

            return null;
        }
        if ($worker) {
            return "{$details['name']}'s details saved.";
        }

        $left = $this->batch->workorder->quotaLeft();
        $former = $this->formerWorker;

        return "Added {$details['name']} to batch {$this->batch->batch_no}. {$left} ".str('place')->plural($left).' left in the quota.'
            .($former ? " Their passport no. was in Labour before: {$former->name}, {$former->substatusLabel()}." : '');
    }

    public function render(): View
    {
        return view('livewire.vdr.batches.worker-form', ['labels' => VdrBiodata::LABELS])
            ->layout($this->batchLayout())
            ->title(($this->editing ? 'Edit '.$this->editing->name : 'Add Worker').' · Batch '.$this->batch->batch_no);
    }
}
