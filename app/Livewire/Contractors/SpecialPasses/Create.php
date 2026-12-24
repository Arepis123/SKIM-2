<?php

namespace App\Livewire\Contractors\SpecialPasses;

use App\Models\ApprovalRequest;
use App\Models\Contractor;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/** New special pass application for one or more of a contractor's workers. */
#[Layout('layouts.app')]
#[Title('New Special Pass Application')]
class Create extends Component
{
    public Contractor $contractor;

    public string $reason = '';

    public string $appliedAt = '';

    /** @var array<int, string> Selected worker IDs. */
    public array $workerIds = [];

    public string $search = '';

    public function mount(Contractor $contractor): void
    {
        $this->contractor = $contractor;
        $this->appliedAt = today()->toDateString();
    }

    #[Computed]
    public function workers()
    {
        $term = trim($this->search);

        // Only workers still with the contractor can be put on a special pass.
        return $this->contractor->workerRecords()
            ->where('status', 'active')
            ->when($term !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('name', 'like', "%{$term}%")
                ->orWhere('passport_no', 'like', "%{$term}%")
                ->orWhere('nationality', 'like', "%{$term}%")))
            ->get();
    }

    /** Workers who already have a pending or in-force pass can't be selected. */
    #[Computed]
    public function unavailableIds(): array
    {
        return $this->contractor->workerIdsWithOpenPass();
    }

    public function submit()
    {
        $this->validate([
            'reason' => ['required', 'string', 'max:200'],
            'appliedAt' => ['required', 'date', 'before_or_equal:today'],
            'workerIds' => ['required', 'array', 'min:1'],
            'workerIds.*' => [
                Rule::exists('workers', 'id')->where('contractor_id', $this->contractor->id),
                Rule::notIn($this->unavailableIds),
            ],
        ], [
            'workerIds.required' => 'Select at least one worker.',
            'workerIds.*.not_in' => 'One of the selected workers already has a special pass that is pending or in force.',
            'appliedAt.before_or_equal' => 'The application date cannot be in the future.',
        ], [
            'appliedAt' => 'application date',
        ]);

        $application = $this->contractor->specialPassApplications()->create([
            'reason' => trim($this->reason),
            'applied_at' => $this->appliedAt,
            'applied_by' => auth()->user()->name,
        ]);

        foreach ($this->contractor->workerRecords()->where('status', 'active')->whereIn('id', $this->workerIds)->get() as $worker) {
            $application->passes()->create([
                'contractor_id' => $this->contractor->id,
                'worker_id' => $worker->id,
                'worker_name' => $worker->name,
                'passport_no' => $worker->passport_no,
                'nationality' => $worker->nationality,
            ])->linkToRenewals(auth()->user()->name);
        }

        $request = ApprovalRequest::send($application, auth()->user());
        session()->flash('toast', "Special pass application {$application->fresh()->reference_no} sent for approval: {$request->sentToLabel()}.");

        return $this->redirect(route('contractors.show', [$this->contractor, 'tab' => 'special-pass']), navigate: true);
    }

    public function render()
    {
        return view('livewire.contractors.special-passes.create');
    }
}
