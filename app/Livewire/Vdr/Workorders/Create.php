<?php

namespace App\Livewire\Vdr\Workorders;

use App\Livewire\Concerns\SearchesContractors;
use App\Models\Contractor;
use App\Models\VdrLog;
use App\Models\VdrWorkorder;
use App\Models\Worker;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * New VDR workorder: a contractor, the type of workers it brings in (Normal or Outsource, never both) and the
 * government's quota approval for them. Batches of workers are registered under it afterwards. Opened with
 * ?contractor=ID to start from a contractor.
 */
#[Layout('layouts.app')]
#[Title('New workorder')]
class Create extends Component
{
    use SearchesContractors;

    public string $contractorId = '';

    /** What is typed in the contractor picker. */
    public string $contractorSearch = '';

    /** "normal" or "outsource" (Worker::TYPES). */
    public string $workerType = '';

    public string $submittedAt = '';

    public string $ackNo = '';

    public string $approvalNo = '';

    public string $approvedCount = '';

    public string $approvedAt = '';

    public string $expiresAt = '';

    public function mount(): void
    {
        $this->submittedAt = today()->toDateString();

        if ($contractor = Contractor::where('status', 'active')->find((int) request()->query('contractor'))) {
            $this->contractorId = (string) $contractor->id;
        }
    }

    /** A quota approval is valid for a year: suggest the expiry date. */
    public function updatedApprovedAt(): void
    {
        if ($this->approvedAt !== '') {
            $this->expiresAt = Carbon::parse($this->approvedAt)->addYear()->toDateString();
        }
    }

    /** Only an active contractor can bring in workers. */
    #[Computed]
    public function contractorOptions(): Collection
    {
        return $this->contractorOptionsFor(Contractor::where('status', 'active'), $this->contractorSearch, $this->contractorId);
    }

    #[Computed]
    public function contractor(): ?Contractor
    {
        return $this->contractorId ? Contractor::find((int) $this->contractorId) : null;
    }

    /**
     * The contractor's workorders of the chosen type whose quota still has places, to avoid opening a second one by
     * mistake. One of the other type is no reason not to: Normal and Outsource workers never share a workorder.
     */
    #[Computed]
    public function openWorkorders(): Collection
    {
        if (! $this->contractor || ! isset(Worker::TYPES[$this->workerType])) {
            return new Collection;
        }

        return VdrWorkorder::where('contractor_id', $this->contractor->id)->where('worker_type', $this->workerType)
            ->quotaState('open')->with('quota', 'act446Quota')->withCount('workers')->get();
    }

    public function submit()
    {
        $this->validate([
            'contractorId' => ['required', Rule::exists('contractors', 'id')->where('status', 'active')],
            'workerType' => ['required', Rule::in(array_keys(Worker::TYPES))],
            'submittedAt' => ['required', 'date', 'before_or_equal:today'],
            'ackNo' => ['nullable', 'string', 'max:50'],
            'approvalNo' => ['required', 'string', 'max:100'],
            'approvedCount' => ['required', 'integer', 'min:1', 'max:1000'],
            'approvedAt' => ['required', 'date', 'before_or_equal:today'],
            'expiresAt' => ['required', 'date', 'after:approvedAt', 'after_or_equal:today'],
        ], [
            'contractorId.exists' => 'Choose an active contractor.',
            'expiresAt.after_or_equal' => 'This quota approval has expired. A workorder needs a quota that is still valid.',
        ], [
            'contractorId' => 'contractor',
            'workerType' => 'worker type',
            'submittedAt' => 'date submitted',
            'ackNo' => 'acknowledgement no.',
            'approvalNo' => 'approval no.',
            'approvedCount' => 'workers approved',
            'approvedAt' => 'approval date',
            'expiresAt' => 'expiry date',
        ]);

        $workorder = DB::transaction(function () {
            $submittedAt = Carbon::parse($this->submittedAt);
            $workorder = VdrWorkorder::create([
                'contractor_id' => (int) $this->contractorId,
                'worker_type' => $this->workerType,
                'workorder_no' => VdrWorkorder::nextWorkorderNo($submittedAt),
                'ack_no' => trim($this->ackNo) ?: null,
                'submitted_at' => $submittedAt,
                'created_by' => auth()->user()->name,
            ]);
            // The quota approval, and its Act 446 approval: the same until staff change it on the Quota page
            $approval = [
                'approval_no' => trim($this->approvalNo),
                'approved_count' => (int) $this->approvedCount,
                'approved_at' => $this->approvedAt,
                'expires_at' => $this->expiresAt,
            ];
            $workorder->quota()->create($approval);
            $workorder->act446Quota()->create($approval);
            VdrLog::event($workorder, 'Workorder created for '.mb_strtolower($workorder->workerTypeLabel()).' workers, with a quota of '.(int) $this->approvedCount.' '.str('worker')->plural((int) $this->approvedCount).'.', auth()->user()->name);

            return $workorder;
        });

        session()->flash('toast', "Workorder {$workorder->workorder_no} created. Register its first batch of workers.");

        return $this->redirect(route('vdr.workorders.show', $workorder), navigate: true);
    }

    public function render()
    {
        return view('livewire.vdr.workorders.create');
    }
}
