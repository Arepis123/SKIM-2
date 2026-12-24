<?php

namespace App\Livewire\OutsourceRenewals;

use App\Livewire\Concerns\PicksWorkersByContractor;
use App\Models\OutsourceRenewal;
use App\Models\OutsourceRenewalWorker;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Renewal > Outsource renewal > Record FOMEMA (/outsource-renewals/{renewal}/fomema): workers registered on FOMEMA
 * (at a clinic, if given), their result, or an appeal, for the workers ticked, a contractor's at a time
 * (PicksWorkersByContractor). A page, not a modal, as a batch is often 20 workers or more (the user, 23 Dec 2026).
 * Unfit needs the reason (OptionLists 'fomema-unfit-reasons' suggested). See OutsourceRenewal::recordFomema().
 */
#[Layout('layouts.app')]
class RecordFomema extends Component
{
    use PicksWorkersByContractor;

    public OutsourceRenewal $renewal;

    /** An OutsourceRenewal::FOMEMA_ACTIONS key. */
    #[Url]
    public string $action = 'registered';

    public string $date = '';

    public string $clinic = '';

    /** Why FOMEMA found the workers ticked unfit (OptionLists 'fomema-unfit-reasons', or typed). */
    public string $unfitReason = '';

    public function mount(OutsourceRenewal $renewal): void
    {
        $this->renewal = $renewal;

        if (! $renewal->isOpenForFomema()) {
            $this->redirect(route('outsource-renewals.show', $renewal), navigate: true);

            return;
        }

        if (! isset(OutsourceRenewal::FOMEMA_ACTIONS[$this->action])) {
            $this->action = 'registered';
        }
        $this->date = today()->toDateString();
        $this->ticks = self::ticksFor($this->groups);
    }

    public function updatedAction(): void
    {
        abort_unless(isset(OutsourceRenewal::FOMEMA_ACTIONS[$this->action]), 400);
        $this->resetValidation();
        unset($this->workers, $this->groups);
        $this->ticks = self::ticksFor($this->groups);
    }

    /** @return Collection<int, OutsourceRenewalWorker> the workers the FOMEMA action chosen can be recorded for */
    #[Computed]
    public function workers(): Collection
    {
        return $this->renewal->workers()->with('labourWorker.contractor', 'contractor')->get()
            ->filter(fn (OutsourceRenewalWorker $w) => $w->canRecordFomema($this->action))->values();
    }

    /** @return array<string, array{name: string, workers: Collection<int, OutsourceRenewalWorker>}> */
    #[Computed]
    public function groups(): array
    {
        return self::byContractor($this->workers);
    }

    public function submit()
    {
        abort_unless($this->renewal->isOpenForFomema(), 400);
        $this->validate([
            'action' => ['required', Rule::in(array_keys(OutsourceRenewal::FOMEMA_ACTIONS))],
            ...$this->tickRules($this->workers),
            'date' => ['required', 'date', 'before_or_equal:today', 'after_or_equal:'.$this->renewal->submitted_at->format('Y-m-d')],
            'clinic' => ['nullable', 'string', 'max:150'],
            'unfitReason' => [Rule::requiredIf($this->action === 'unfit'), 'nullable', 'string', 'max:150'],
        ], [
            'ticks.*.*.in' => 'A worker ticked has moved on since. Reload the page and try again.',
            'unfitReason.required' => 'Give the reason FOMEMA found them unfit.',
        ], ['unfitReason' => 'reason']);

        $ids = $this->tickedIds();
        $this->renewal->recordFomema(auth()->user(), Carbon::parse($this->date), $this->action, $ids, $this->clinic,
            $this->action === 'unfit' ? $this->unfitReason : null);

        $count = count($ids);
        session()->flash('toast', 'FOMEMA: '.lcfirst(OutsourceRenewal::FOMEMA_ACTIONS[$this->action]['label']).' for '.$count.' '.str('worker')->plural($count).'.');

        return $this->redirect(route('outsource-renewals.show', $this->renewal), navigate: true);
    }

    public function render()
    {
        return view('livewire.outsource-renewals.record-fomema')->title('Record FOMEMA · '.$this->renewal->workorder_no);
    }
}
