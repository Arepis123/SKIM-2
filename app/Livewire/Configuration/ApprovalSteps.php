<?php

namespace App\Livewire\Configuration;

use App\Livewire\Concerns\SuperAdminOnly;
use App\Models\ApprovalFlow;
use App\Models\ApprovalFlowStep;
use App\Models\User;
use Closure;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Configuration > Approvals > Approval Steps: each kind of application that needs approval (ApprovalFlow::TYPES), with
 * its approval steps in order, the one user picked to approve each, and whether its approvers may reject it.
 *
 * Super Admin add a step, rename it, pick its approver, move it up or down, or delete it, but for the only one left.
 * Requests already sent finish on the steps they were sent with; a new approver takes over what waits at theirs.
 * Reject is switched on or off for each kind, at once for those waiting too.
 */
class ApprovalSteps extends Component
{
    use SuperAdminOnly;

    /** The kind a step is being added to, in the modal, or null. */
    #[Locked]
    public ?int $flowId = null;

    /** The step being edited in the modal, or null when adding one. */
    #[Locked]
    public ?int $stepId = null;

    public string $stepName = '';

    /** A user's id, as the select gives it. */
    public string $approver = '';

    /** @var array<int, bool> Reject on or off, by each kind's id. */
    public array $rejects = [];

    public function mount(): void
    {
        $this->rejects = ApprovalFlow::pluck('can_reject', 'id')->all();
    }

    /**
     * The kinds of application in menu order of their module, each with its steps and their approvers.
     *
     * @return Collection<int, ApprovalFlow>
     */
    #[Computed]
    public function flows(): Collection
    {
        $order = array_flip(array_keys(ApprovalFlow::TYPES));
        $flows = ApprovalFlow::with('steps.approver.awayNow.standIn')->get()->sortBy(fn (ApprovalFlow $flow) => $order[$flow->type] ?? PHP_INT_MAX)->values();

        $flows->each(fn (ApprovalFlow $flow) => $flow->steps->each->setRelation('flow', $flow));

        return $flows;
    }

    /**
     * Steps deleted from their kind's setup that requests sent before still wait at, by kind: their approver can still
     * be changed, so nothing waits for someone who has left.
     *
     * @return array<int, Collection<int, ApprovalFlowStep>>
     */
    #[Computed]
    public function finishing(): array
    {
        return ApprovalFlowStep::with('approver.awayNow.standIn', 'flow')->whereNotNull('retired_at')->orderBy('sort')->get()
            ->filter(fn (ApprovalFlowStep $step) => $step->waitingRequests()->exists())
            ->groupBy('approval_flow_id')->all();
    }

    /** The kind the modal is for. */
    #[Computed]
    public function flow(): ?ApprovalFlow
    {
        return $this->flowId ? ApprovalFlow::find($this->flowId) : null;
    }

    #[Computed]
    public function step(): ?ApprovalFlowStep
    {
        return $this->stepId ? ApprovalFlowStep::with('flow', 'approver')->find($this->stepId) : null;
    }

    /**
     * Who can be picked in the modal: those who may approve this kind (ApprovalFlow::eligibleApprovers).
     *
     * @return Collection<int, User>
     */
    #[Computed]
    public function approvers(): Collection
    {
        return $this->flow?->eligibleApprovers() ?? new Collection;
    }

    public function updatedRejects(mixed $on, string $flowId): void
    {
        $flow = ApprovalFlow::findOrFail((int) $flowId);
        $flow->update(['can_reject' => (bool) $on]);
        unset($this->flows);
        Flux::toast(variant: 'success', text: $flow->can_reject
            ? "{$flow->label()}: approvers may now reject it for good."
            : "{$flow->label()}: approvers can no longer reject it, only return it for correction.");
    }

    public function startAdd(int $flowId): void
    {
        $this->resetForm();
        $this->flowId = ApprovalFlow::findOrFail($flowId)->id;
        Flux::modal('approval-step')->show();
    }

    public function startEdit(int $stepId): void
    {
        $step = $this->findStep($stepId);
        $this->resetForm();
        $this->flowId = $step->approval_flow_id;
        $this->stepId = $step->id;
        $this->stepName = $step->name;
        // One who can no longer approve it isn't offered: pick someone else, or leave it to change the name only
        $this->approver = (string) $step->approver_id;
        Flux::modal('approval-step')->show();
    }

    /** Adds the step before the last one, or saves its name and approver. */
    public function save(): void
    {
        $flow = ApprovalFlow::findOrFail((int) $this->flowId);
        $step = $this->stepId ? $this->findStep($this->stepId) : null;
        $this->stepName = Str::squish($this->stepName);

        $this->validate([
            'stepName' => ['required', 'string', 'max:120', function (string $attribute, mixed $value, Closure $fail) use ($flow, $step): void {
                $taken = $flow->steps()->when($step, fn ($query) => $query->whereKeyNot($step->id))->pluck('name')
                    ->contains(fn (string $name) => Str::lower($name) === Str::lower($value));
                if ($taken) {
                    $fail("{$flow->label()} already has a step with this name.");
                }
            }],
            'approver' => ['required', function (string $attribute, mixed $value, Closure $fail) use ($step): void {
                if ((int) $value !== $step?->approver_id && ! $this->approvers->contains('id', (int) $value)) {
                    $fail('Pick someone from the list: they need to be active and open the module.');
                }
            }],
        ], [
            'approver.required' => 'Pick who approves it.',
        ], ['stepName' => 'step name']);

        $approver = User::findOrFail((int) $this->approver);

        if ($step) {
            $changed = $step->approver_id !== $approver->id;
            $step->update(['name' => $this->stepName]);
            $step->nameApprover($approver, auth()->user());
            $said = "Saved “{$step->name}”.".($changed ? " {$approver->name} approves it from now on and has been told." : '');
        } else {
            $step = $flow->addStep($this->stepName, $approver, auth()->user());
            $said = "Added “{$step->name}” to {$flow->label()}. {$approver->name} has been told.";
        }

        Flux::modal('approval-step')->close();
        Flux::toast(variant: 'success', text: $said);
        $this->resetForm();
        unset($this->flows, $this->finishing);
    }

    /** Puts a step at a new place, counted from 0 (Move up and Move down). */
    public function move(int $stepId, int $position): void
    {
        $step = $this->findStep($stepId);
        abort_if($step->retired_at !== null, 404);

        $step->flow->moveStep($step, $position);
        unset($this->flows);
    }

    /** Every kind keeps at least one step. */
    public function delete(int $stepId): void
    {
        $step = $this->findStep($stepId);
        abort_if($step->retired_at !== null, 404);

        if ($step->flow->steps()->count() === 1) {
            Flux::toast(variant: 'warning', text: "Can't delete “{$step->name}”: {$step->flow->label()} needs at least one step.");

            return;
        }

        $waiting = $step->waitingRequests()->count();
        $step->remove(auth()->user());

        Flux::toast(text: "Deleted “{$step->name}”.".($waiting ? " {$waiting} ".Str::plural('request', $waiting).' already waiting at it still '.($waiting === 1 ? 'needs' : 'need').' its decision.' : ''));
        unset($this->flows, $this->finishing);
    }

    public function resetForm(): void
    {
        $this->reset('flowId', 'stepId', 'stepName', 'approver');
        $this->resetValidation();
        unset($this->flow, $this->step, $this->approvers);
    }

    private function findStep(int $id): ApprovalFlowStep
    {
        return ApprovalFlowStep::with('flow', 'approver')->findOrFail($id);
    }

    public function render()
    {
        return view('livewire.configuration.approval-steps');
    }
}
