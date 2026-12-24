<?php

namespace App\Livewire\Configuration;

use App\Livewire\Concerns\SuperAdminOnly;
use App\Models\ListOption;
use App\Models\Worker;
use Flux\Flux;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * Configuration > Labour > Cancel Permit Fees: what a contractor pays CLAB, by the worker's nationality, to cancel at JIM
 * the permit of a runaway worker no longer with them (RunawayCheck). Kept on each value in Labour > Nationalities, so a
 * renamed nationality keeps its fee. Started from legacy's last rates; a nationality without one shows none.
 */
class CancelPermitFees extends Component
{
    use SuperAdminOnly;

    /** The nationality being changed. */
    public ?int $editingId = null;

    public string $fee = '';

    /**
     * Every nationality, hidden ones too, in Nationalities' order.
     *
     * @return Collection<int, ListOption>
     */
    #[Computed]
    public function nationalities(): Collection
    {
        return ListOption::inList('nationalities')->get();
    }

    /** How many workers of each nationality are Runaway now, the ones a fee may be due for. */
    #[Computed]
    public function runaways(): array
    {
        return Worker::where('substatus', Worker::RUNAWAY_SUBSTATUS)->groupBy('nationality')->selectRaw('nationality, count(*) as total')
            ->pluck('total', 'nationality')->all();
    }

    #[Computed]
    public function editing(): ?ListOption
    {
        return $this->editingId ? $this->nationalities->firstWhere('id', $this->editingId) : null;
    }

    public function startEdit(int $id): void
    {
        $nationality = $this->nationalities->firstWhere('id', $id);
        abort_unless($nationality, 404);

        $this->resetValidation();
        $this->editingId = $nationality->id;
        $this->fee = $nationality->cancel_permit_fee !== null ? (string) (float) $nationality->cancel_permit_fee : '';
        Flux::modal('cancel-permit-fee')->show();
    }

    /** Saves the fee, or takes it away when left blank. */
    public function save(): void
    {
        $nationality = $this->editing;
        abort_unless($nationality, 404);

        $this->validate(['fee' => ['nullable', 'numeric', 'min:0', 'max:99999']], [], ['fee' => 'fee']);

        $fee = trim($this->fee) === '' ? null : round((float) $this->fee, 2);
        $nationality->update(['cancel_permit_fee' => $fee]);

        Flux::modal('cancel-permit-fee')->close();
        Flux::toast(variant: 'success', text: $fee === null
            ? "{$nationality->value} has no Cancel Permit fee now."
            : "{$nationality->value}'s Cancel Permit fee is RM ".number_format($fee, 2).'.');
        $this->reset('editingId', 'fee');
        unset($this->nationalities);
    }

    public function render()
    {
        return view('livewire.configuration.cancel-permit-fees');
    }
}
