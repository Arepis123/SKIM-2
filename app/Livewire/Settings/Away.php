<?php

namespace App\Livewire\Settings;

use App\Livewire\Concerns\SetsStandIns;
use App\Models\ApprovalDelegation;
use App\Models\ApprovalFlowStep;
use App\Models\User;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * Settings > Away, for approvers (Configuration > Approval Steps): the days they are away and who stands in for them,
 * set and ended by themselves (ApprovalDelegation). The stand-in and Super Admins are told. It is also where the CEO,
 * who has no bell, sees a period a Super Admin set or ended for them.
 */
class Away extends Component
{
    use SetsStandIns;

    /** Days a period stays listed once it is over. */
    public const KEEP_LISTED = 30;

    protected function away(): User
    {
        return auth()->user();
    }

    /**
     * The approval steps they approve, which a stand-in would decide.
     *
     * @return Collection<int, ApprovalFlowStep>
     */
    #[Computed]
    public function steps(): Collection
    {
        return ApprovalDelegation::stepsOf($this->away());
    }

    /**
     * Their periods: now, to come, and those over in the last month.
     *
     * @return Collection<int, ApprovalDelegation>
     */
    #[Computed]
    public function periods(): Collection
    {
        return $this->away()->awayPeriods()->with('approver', 'standIn')->whereDate('ends_on', '>=', today()->subDays(self::KEEP_LISTED))->get()
            ->reject(fn (ApprovalDelegation $period) => $period->ended_at?->lt(today()->subDays(self::KEEP_LISTED)))->values();
    }

    public function start(): void
    {
        abort_if($this->steps->isEmpty(), 403);
        $this->resetForm();
        Flux::modal('away-period')->show();
    }

    public function save(): void
    {
        abort_if($this->steps->isEmpty(), 403);
        $period = $this->setPeriod($this->away());

        Flux::modal('away-period')->close();
        Flux::toast(variant: 'success', text: "{$period->stand_in_name} stands in for you from {$period->dates()}, and has been told.");
        $this->resetForm();
        unset($this->periods);
        $this->dispatch('notifications-changed');
    }

    /** Ends one of their periods early, or cancels one to come. */
    public function end(int $id): void
    {
        $period = $this->away()->awayPeriods()->findOrFail($id);
        $period->end($this->away());

        Flux::toast(text: "{$period->stand_in_name} no longer stands in for you, and has been told.");
        unset($this->periods);
    }

    public function render()
    {
        return view('livewire.settings.away');
    }
}
