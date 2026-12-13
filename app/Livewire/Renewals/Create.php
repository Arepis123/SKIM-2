<?php

namespace App\Livewire\Renewals;

use App\Livewire\Concerns\SearchesContractors;
use App\Models\Contractor;
use App\Models\PermitRenewal;
use App\Models\PermitRenewalLog;
use App\Models\VdrBatch;
use App\Models\Worker;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * New PLKS renewal: a contractor's counter application to renew its Normal workers' work permits (see PermitRenewal).
 * Staff key in who brought it, tick off the documents and fees that came with it, and pick the workers: the contractor's
 * active Normal workers, the most urgent permits first, with a warning where one applies. The workorder type follows the
 * workers picked (Special Pass once a permit had expired by the date submitted) until staff choose it themselves. Only an
 * expired CLAB membership stops the application. It starts as a draft. Opened with ?contractor=ID or ?worker=ID to start
 * from a contractor or a worker.
 */
#[Layout('layouts.app')]
#[Title('New PLKS renewal')]
class Create extends Component
{
    use SearchesContractors;

    public string $contractorId = '';

    /** What is typed in the contractor picker. */
    public string $contractorSearch = '';

    public string $branch = 'KL';

    /** A PermitRenewal::WORKORDER_TYPES key. */
    public string $workorderType = 'plks';

    /** Staff chose the workorder type: it no longer follows the workers picked. */
    public bool $workorderTypeChosen = false;

    public string $submittedAt = '';

    public string $personInCharge = '';

    public string $attendingOfficer = '';

    public string $senderName = '';

    public string $senderIcNo = '';

    public string $senderPhone = '';

    public string $senderEmail = '';

    /** @var list<string> PermitRenewal::REQUIRED_DOCUMENTS keys that came with the application */
    public array $documents = [];

    public string $receiptNo = '';

    /** @var list<string> PermitRenewal::FEES keys the official receipt covers */
    public array $fees = [];

    /** @var list<string> selected worker IDs */
    public array $workerIds = [];

    public string $search = '';

    public function mount(): void
    {
        $this->submittedAt = today()->toDateString();
        $this->personInCharge = auth()->user()->name;

        if ($worker = Worker::find((int) request()->query('worker'))) {
            $this->chooseContractor((string) $worker->contractor_id);
            if (! PermitRenewal::workerProblem($worker, PermitRenewal::workerIdsInOpenRenewals())) {
                $this->workerIds = [(string) $worker->id];
                $this->followWorkers();
            }
        } elseif ($contractor = Contractor::find((int) request()->query('contractor'))) {
            $this->chooseContractor((string) $contractor->id);
        }
    }

    /** Another contractor: another list of workers, and its person in charge as the sender. */
    public function updatedContractorId(): void
    {
        $this->chooseContractor($this->contractorId);
    }

    public function updatedWorkerIds(): void
    {
        $this->followWorkers();
    }

    public function updatedSubmittedAt(): void
    {
        $this->followWorkers();
    }

    public function updatedWorkorderType(): void
    {
        $this->workorderTypeChosen = true;
    }

    /** Until staff choose it, the workorder type is what the workers picked call for. */
    private function followWorkers(): void
    {
        if (! $this->workorderTypeChosen) {
            $this->workorderType = PermitRenewal::workorderTypeFor($this->pickedPermitDates(), $this->submittedOn());
        }
    }

    /** @return SupportCollection<int, ?Carbon> the picked workers' permit dates */
    private function pickedPermitDates(): SupportCollection
    {
        return Worker::whereKey(array_map('intval', $this->workerIds))->get(['id', 'permit_expires_at'])->pluck('permit_expires_at');
    }

    private function submittedOn(): Carbon
    {
        return rescue(fn () => Carbon::parse($this->submittedAt), today(), report: false);
    }

    /** What staff should know when the workorder type doesn't fit the workers picked, or null. */
    #[Computed]
    public function typeWarning(): ?string
    {
        return $this->workerIds ? PermitRenewal::workorderTypeWarning($this->workorderType, $this->pickedPermitDates(), $this->submittedOn()) : null;
    }

    private function chooseContractor(string $id): void
    {
        $this->contractorId = $id;
        $this->reset('workerIds', 'search', 'workorderType', 'workorderTypeChosen');
        unset($this->contractor);

        if ($contractor = $this->contractor) {
            $this->senderName = (string) $contractor->pic_name;
            $this->senderPhone = (string) $contractor->phone;
            $this->senderEmail = (string) $contractor->email;
        }
    }

    /** Contractors with active Normal workers. */
    #[Computed]
    public function contractorOptions(): Collection
    {
        return $this->contractorOptionsFor(
            Contractor::query()->whereIn('contractors.id', Worker::where('status', 'active')->where('type', 'normal')->select('contractor_id')),
            $this->contractorSearch, $this->contractorId);
    }

    #[Computed]
    public function contractor(): ?Contractor
    {
        return $this->contractorId !== '' ? Contractor::find((int) $this->contractorId) : null;
    }

    /** The contractor's active Normal workers: only they can be renewed here. */
    private function candidates(): HasMany
    {
        return $this->contractor->workerRecords()->where('status', 'active')->where('type', 'normal');
    }

    /** The workers to choose from, the most urgent permit first (no permit date on record: last). */
    #[Computed]
    public function workers(): Collection
    {
        if (! $this->contractor) {
            return new Collection;
        }

        $term = trim($this->search);

        return $this->candidates()
            ->when($term !== '', fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->where('name', 'like', "%{$term}%")
                ->orWhere('passport_no', 'like', "%{$term}%")
                ->orWhere('permit_no', 'like', "%{$term}%")))
            ->orderByRaw('permit_expires_at is null')->orderBy('permit_expires_at')->orderBy('name')
            ->get();
    }

    /**
     * Workers who can't be in this renewal, with the reason: they are in another one.
     *
     * @return array<int, string> worker ID => reason
     */
    #[Computed]
    public function unavailable(): array
    {
        if (! $this->contractor) {
            return [];
        }

        $openIds = PermitRenewal::workerIdsInOpenRenewals();

        return $this->candidates()->get()
            ->mapWithKeys(fn (Worker $worker) => [$worker->id => PermitRenewal::workerProblem($worker, $openIds)])
            ->filter()->all();
    }

    public function submit()
    {
        $selectable = $this->contractor
            ? array_diff($this->candidates()->pluck('id')->all(), array_keys($this->unavailable))
            : [];

        $this->validate([
            'contractorId' => ['required', Rule::exists('contractors', 'id'), function (string $attribute, mixed $value, \Closure $fail) {
                if ($problem = PermitRenewal::contractorProblem($this->contractor)) {
                    $fail($problem);
                }
            }],
            'branch' => ['required', Rule::in(array_keys(VdrBatch::BRANCHES))],
            'workorderType' => ['required', Rule::in(array_keys(PermitRenewal::WORKORDER_TYPES))],
            'submittedAt' => ['required', 'date', 'before_or_equal:today'],
            'personInCharge' => ['required', 'string', 'max:255'],
            'attendingOfficer' => ['nullable', 'string', 'max:255'],
            'senderName' => ['required', 'string', 'max:255'],
            'senderIcNo' => ['nullable', 'string', 'max:20'],
            'senderPhone' => ['required', 'string', 'max:30'],
            'senderEmail' => ['nullable', 'email', 'max:255'],
            'documents' => ['array'],
            'documents.*' => [Rule::in(array_keys(PermitRenewal::REQUIRED_DOCUMENTS))],
            'receiptNo' => ['nullable', 'string', 'max:50'],
            'fees' => ['array'],
            'fees.*' => [Rule::in(array_keys(PermitRenewal::FEES))],
            'workerIds' => ['required', 'array', 'min:1'],
            'workerIds.*' => [Rule::in($selectable)],
        ], [
            'contractorId.required' => 'Choose the contractor.',
            'workerIds.required' => 'Select at least one worker.',
            'workerIds.*.in' => 'One of the selected workers can no longer be in this renewal. Check the list and try again.',
        ], [
            'contractorId' => 'contractor',
            'submittedAt' => 'date submitted',
            'personInCharge' => 'person in charge',
            'workorderType' => 'workorder type',
            'senderIcNo' => 'sender IC no.',
            'senderPhone' => 'sender phone',
            'senderEmail' => 'sender email',
            'receiptNo' => 'official receipt no.',
        ]);

        $by = auth()->user()->name;
        $submittedAt = Carbon::parse($this->submittedAt);

        $renewal = DB::transaction(function () use ($by, $submittedAt) {
            $renewal = PermitRenewal::create([
                'workorder_no' => PermitRenewal::nextWorkorderNo($submittedAt),
                'workorder_type' => $this->workorderType,
                'contractor_id' => $this->contractor->id,
                'branch' => $this->branch,
                'status' => 'draft',
                'submitted_at' => $submittedAt,
                'person_in_charge' => trim($this->personInCharge),
                'attending_officer' => trim($this->attendingOfficer) ?: null,
                'created_by' => $by,
                'sender_name' => trim($this->senderName),
                'sender_ic_no' => trim($this->senderIcNo) ?: null,
                'sender_phone' => trim($this->senderPhone),
                'sender_email' => trim($this->senderEmail) ?: null,
                // Documents that came with the application were received on the day it was submitted
                'documents_received' => collect($this->documents)->unique()
                    ->mapWithKeys(fn (string $key) => [$key => ['on' => $submittedAt->toDateString(), 'by' => $by]])->all() ?: null,
                'receipt_no' => trim($this->receiptNo) ?: null,
                'fees' => array_values(array_unique($this->fees)) ?: null,
            ]);

            $ids = array_map('intval', $this->workerIds);
            $picked = Worker::whereKey($ids)->get()->sortBy(fn (Worker $worker) => array_search($worker->id, $ids, true));
            $renewal->addWorkers($picked);
            PermitRenewalLog::event($renewal, $renewal->workorderTypeLabel().' application received at the counter as a draft with '.$picked->count().' '.str('worker')->plural($picked->count()).'.', $by);

            return $renewal;
        });

        session()->flash('toast', "PLKS renewal {$renewal->workorder_no} ({$renewal->workorderTypeLabel()}) saved as a draft with {$renewal->workers_count} ".str('worker')->plural($renewal->workers_count).'.');

        return $this->redirect(route('renewals.show', $renewal), navigate: true);
    }

    public function render()
    {
        return view('livewire.renewals.create');
    }
}
