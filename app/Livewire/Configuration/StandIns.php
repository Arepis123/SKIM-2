<?php

namespace App\Livewire\Configuration;

use App\Livewire\Concerns\SetsStandIns;
use App\Livewire\Concerns\SuperAdminOnly;
use App\Models\ApprovalDelegation;
use App\Models\User;
use Flux\Flux;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Configuration > Approvals > Stand-Ins: every period an approver is away and who stands in for them
 * (ApprovalDelegation): those now and to come, then the past ones, kept for good. Super Admin sets one for any approver
 * (Settings > Away is where they set their own), or ends one early; the approver and the stand-in are told.
 */
class StandIns extends Component
{
    use SetsStandIns;
    use SuperAdminOnly;
    use WithPagination;

    /** The approver who is away: an id, as the select gives it. */
    public string $approver = '';

    /**
     * The approvers a stand-in can be set for, by name.
     *
     * @return Collection<int, User>
     */
    #[Computed]
    public function approvers(): Collection
    {
        return ApprovalDelegation::approvers();
    }

    protected function away(): ?User
    {
        return $this->approvers->firstWhere('id', (int) $this->approver);
    }

    /** Another approver: someone else may stand in for them. */
    public function updatedApprover(): void
    {
        $this->reset('standIn');
        $this->resetValidation();
    }

    /** @return Collection<int, ApprovalDelegation> those in force today, then to come */
    #[Computed]
    public function open(): Collection
    {
        return ApprovalDelegation::with('approver', 'standIn')->notOver()->orderBy('starts_on')->orderBy('id')->get();
    }

    /** @return LengthAwarePaginator<int, ApprovalDelegation> those over, ended early or cancelled, latest first */
    #[Computed]
    public function past(): LengthAwarePaginator
    {
        return ApprovalDelegation::whereNotNull('ended_at')->orWhereDate('ends_on', '<', today())->orderByDesc('starts_on')->orderByDesc('id')->paginate(10);
    }

    public function start(): void
    {
        $this->reset('approver');
        $this->resetForm();
        Flux::modal('stand-in')->show();
    }

    public function save(): void
    {
        $this->validate(['approver' => ['required']], ['approver.required' => 'Pick who is away.']);
        $away = $this->away();
        abort_unless($away !== null, 404);
        $period = $this->setPeriod($away);

        Flux::modal('stand-in')->close();
        Flux::toast(variant: 'success', text: "{$period->stand_in_name} stands in for {$period->approver_name} from {$period->dates()}. Both have been told.");
        $this->reset('approver');
        $this->resetForm();
        unset($this->open);
    }

    /** Ends a period early, or cancels one to come. */
    public function end(int $id): void
    {
        $period = ApprovalDelegation::findOrFail($id);
        $period->end(auth()->user());

        Flux::toast(text: "{$period->stand_in_name} no longer stands in for {$period->approver_name}. Both have been told.");
        unset($this->open, $this->past);
    }

    public function render()
    {
        return view('livewire.configuration.stand-ins');
    }
}
