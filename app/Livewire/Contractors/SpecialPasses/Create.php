<?php

namespace App\Livewire\Contractors\SpecialPasses;

use App\Models\ApprovalRequest;
use App\Models\Contractor;
use App\Models\SpecialPass;
use App\Models\SpecialPassApplication;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * New special pass application for one or more of a contractor's workers: submitting it sends it for approval
 * (Configuration > Approval Steps).
 *
 * Editing a draft (contractors.special-passes.edit), one returned for correction or taken back: the same form, filled
 * in, which sends it for approval again. Everything is checked again, as for a new one; its own passes don't count, and
 * workers who can no longer be on it are left out and named (leftOut).
 */
#[Layout('layouts.app')]
class Create extends Component
{
    public Contractor $contractor;

    /** The draft being edited. */
    #[Locked]
    public ?int $editingId = null;

    /**
     * Workers of the draft who can no longer be on it, so were left out: their names, with why.
     *
     * @var list<string>
     */
    #[Locked]
    public array $leftOut = [];

    public string $reason = '';

    public string $appliedAt = '';

    /** @var array<int, string> Selected worker IDs. */
    public array $workerIds = [];

    public string $search = '';

    public function mount(Contractor $contractor, ?SpecialPassApplication $application = null): void
    {
        $this->contractor = $contractor;

        if ($application?->exists) {
            abort_unless($application->contractor_id === $contractor->id, 404);
            abort_unless($application->isDraft(), 403, 'Only a draft application can be edited.');
            $this->fillFrom($application);

            return;
        }

        $this->appliedAt = today()->toDateString();
    }

    /** The draft as it is, with the workers who can still be on it. */
    private function fillFrom(SpecialPassApplication $application): void
    {
        $this->fill(['editingId' => $application->id, 'reason' => $application->reason, 'appliedAt' => $application->applied_at->toDateString()]);

        $active = $this->activeWorkers()->pluck('id');
        $why = fn (SpecialPass $pass): ?string => match (true) {
            ! $active->contains($pass->worker_id) => 'no longer an active worker of this contractor',
            in_array($pass->worker_id, $this->unavailableIds, true) => 'on another special pass',
            default => null,
        };
        [$left, $staying] = $application->passes->partition(fn (SpecialPass $pass) => $why($pass) !== null);

        $this->workerIds = $staying->map(fn (SpecialPass $pass) => (string) $pass->worker_id)->values()->all();
        $this->leftOut = $left->map(fn (SpecialPass $pass) => "{$pass->worker_name} ({$why($pass)})")->values()->all();
    }

    #[Computed]
    public function editing(): ?SpecialPassApplication
    {
        return $this->editingId ? $this->contractor->specialPassApplications()->find($this->editingId) : null;
    }

    /** Only workers still with the contractor can be put on a special pass. */
    private function activeWorkers()
    {
        return $this->contractor->workerRecords()->where('status', 'active');
    }

    #[Computed]
    public function workers()
    {
        $term = trim($this->search);

        return $this->activeWorkers()
            ->when($term !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('name', 'like', "%{$term}%")
                ->orWhere('passport_no', 'like', "%{$term}%")
                ->orWhere('nationality', 'like', "%{$term}%")))
            ->get();
    }

    /** Workers on another application that is a draft, pending or in force can't be selected. */
    #[Computed]
    public function unavailableIds(): array
    {
        return $this->contractor->workerIdsWithOpenPass($this->editingId);
    }

    /** Sends a new application for approval, or a draft for approval again. */
    public function submit()
    {
        $editing = $this->editing;
        abort_if($this->editingId && ! $editing?->isDraft(), 403, 'Only a draft application can be edited.');

        $this->validate([
            'reason' => ['required', 'string', 'max:200'],
            'appliedAt' => ['required', 'date', 'before_or_equal:today'],
            'workerIds' => ['required', 'array', 'min:1'],
            'workerIds.*' => [
                Rule::exists('workers', 'id')->where('contractor_id', $this->contractor->id)->where('status', 'active'),
                Rule::notIn($this->unavailableIds),
            ],
        ], [
            'workerIds.required' => 'Select at least one worker.',
            'workerIds.*.exists' => 'One of the selected workers is no longer an active worker of this contractor.',
            'workerIds.*.not_in' => 'One of the selected workers is already on a special pass that is a draft, pending or in force.',
            'appliedAt.before_or_equal' => 'The application date cannot be in the future.',
        ], [
            'appliedAt' => 'application date',
        ]);

        $workers = $this->activeWorkers()->whereIn('id', $this->workerIds)->get();
        $details = ['reason' => trim($this->reason), 'applied_at' => $this->appliedAt];

        if ($editing) {
            abort_unless($editing->sendAgain(auth()->user(), $details, $workers), 403, 'Only a draft application can be edited.');
            $application = $editing;
        } else {
            $application = DB::transaction(function () use ($details, $workers) {
                $application = $this->contractor->specialPassApplications()->create($details + ['applied_by' => auth()->user()->name]);
                $application->putOn($workers, auth()->user()->name);
                ApprovalRequest::send($application, auth()->user());

                return $application;
            });
        }

        session()->flash('toast', "Special pass application {$application->reference_no} sent for approval".($editing ? ' again' : '').": {$application->approvalRequest->sentToLabel()}.");

        return $this->redirect(route('contractors.show', [$this->contractor, 'tab' => 'special-pass']), navigate: true);
    }

    public function render()
    {
        return view('livewire.contractors.special-passes.create')->title($this->editingId ? 'Edit Special Pass Application' : 'New Special Pass Application');
    }
}
