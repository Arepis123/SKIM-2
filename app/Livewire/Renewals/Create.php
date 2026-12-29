<?php

namespace App\Livewire\Renewals;

use App\Livewire\Concerns\SearchesContractors;
use App\Models\Contractor;
use App\Models\PermitRenewal;
use App\Models\PermitRenewalLog;
use App\Models\SpecialPass;
use App\Models\VdrBatch;
use App\Models\Worker;
use App\Support\PhoneNumber;
use Flux\Flux;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithoutUrlPagination;
use Livewire\WithPagination;

/**
 * New PLKS renewal: a contractor's counter application to renew its Normal workers' work permits (see PermitRenewal).
 * Staff key in who brought it, tick off the documents and fees that came with it, and pick the workers: the contractor's
 * active Normal workers, the most urgent permits first, with a warning where one applies; inactive ones too, after them,
 * when staff ask (includeInactive). The workorder type follows the
 * workers picked (Special Pass once a permit had expired by the date submitted) until staff choose it themselves. Only an
 * expired CLAB membership stops the application. It starts as a draft. One application holds workers of one nationality
 * and one year of renewal group: workers picked across them are saved, once staff confirm, as one draft each
 * (PermitRenewal::applicationsFor). The workers are listed 10 a page; those picked stay picked on other pages.
 * Opened with ?contractor=ID or ?worker=ID to start from a contractor or a worker.
 */
#[Layout('layouts.app')]
#[Title('New PLKS Renewal')]
class Create extends Component
{
    use SearchesContractors, WithoutUrlPagination, WithPagination;

    /** Workers listed on a page of the table. */
    private const WORKERS_PER_PAGE = 10;

    /** Null for a moment when the picker's x clears it: updatedContractorId makes it '' again. */
    public ?string $contractorId = '';

    /** What is typed in the contractor picker. */
    public string $contractorSearch = '';

    public string $branch = 'KL';

    /** A PermitRenewal::WORKORDER_TYPES key. */
    public string $workorderType = 'plks';

    /** Staff chose the workorder type: it no longer follows the workers picked. */
    public bool $workorderTypeChosen = false;

    public string $submittedAt = '';

    public string $senderName = '';

    public string $senderIcNo = '';

    /** International, as flux:phone gives it (PhoneNumber) */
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

    /** List the contractor's inactive Normal workers too: they can be renewed, but are seldom meant. */
    public bool $includeInactive = false;

    public function mount(): void
    {
        $this->submittedAt = today()->toDateString();

        if ($worker = Worker::find((int) request()->query('worker'))) {
            $this->includeInactive = $worker->status !== 'active';
            $this->chooseContractor((string) $worker->contractor_id);
            if (! PermitRenewal::workerProblem($worker, PermitRenewal::workerIdsInOpenRenewals())) {
                $this->workerIds = [(string) $worker->id];
                $this->followWorkers();
            }
        } elseif ($contractor = Contractor::find((int) request()->query('contractor'))) {
            $this->chooseContractor((string) $contractor->id);
        }
    }

    /** Another contractor: another list of workers, and its person in charge as the sender. Cleared: neither. */
    public function updatedContractorId(): void
    {
        $this->chooseContractor((string) $this->contractorId);
    }

    public function updatedWorkerIds(): void
    {
        $this->followWorkers();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    /** Inactive workers out of the list again: out of the selection too. */
    public function updatedIncludeInactive(): void
    {
        $this->resetPage();
        if (! $this->includeInactive && $this->contractor) {
            $this->workerIds = array_values(array_intersect($this->workerIds, $this->candidates()->pluck('id')->map(fn ($id) => (string) $id)->all()));
            $this->followWorkers();
        }
    }

    public function updatedSubmittedAt(): void
    {
        $this->followWorkers();
    }

    public function updatedWorkorderType(): void
    {
        $this->workorderTypeChosen = true;
    }

    /**
     * The applications the workers picked make: one, unless they are of more than one nationality or year group.
     *
     * @return SupportCollection<string, SupportCollection<int, Worker>> "Myanmar · Year 1–10" => its workers, in the order picked
     */
    #[Computed]
    public function applications(): SupportCollection
    {
        $ids = array_map('intval', $this->workerIds);

        return PermitRenewal::applicationsFor(Worker::whereKey($ids)->get()->sortBy(fn (Worker $worker) => array_search($worker->id, $ids, true)));
    }

    /**
     * The workers picked with no date of entry on record: their year of renewal, and so the application they belong in,
     * and the 13-year limit can't be worked out until it is keyed in (Labour > Edit worker).
     *
     * @return SupportCollection<int, Worker>
     */
    #[Computed]
    public function pickedWithoutEntryDate(): SupportCollection
    {
        return $this->applications->flatten(1)->filter(fn (Worker $worker) => ! $worker->entered_at)->values();
    }

    /**
     * For the dialog before a split: each application's workers and workorder type.
     *
     * @return list<array{group: string, workers: list<string>, type: string, special: bool}>
     */
    #[Computed]
    public function splitPreview(): array
    {
        return $this->applications->map(fn (SupportCollection $workers, string $group) => [
            'group' => $group,
            'workers' => $workers->pluck('name')->all(),
            'type' => PermitRenewal::WORKORDER_TYPES[$type = $this->typeFor($workers)],
            'special' => $type === 'special_pass',
        ])->values()->all();
    }

    /** An application's workorder type: the one staff chose, or else what its own workers call for. */
    private function typeFor(SupportCollection $workers): string
    {
        return $this->workorderTypeChosen ? $this->workorderType : PermitRenewal::workorderTypeFor($workers->pluck('permit_expires_at'), $this->submittedOn());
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
        $this->resetPage();
        unset($this->contractor);

        if ($contractor = $this->contractor) {
            $this->senderName = (string) $contractor->pic_name;
            $this->senderPhone = PhoneNumber::international($contractor->phone);
            $this->senderEmail = (string) $contractor->email;
        } else {
            $this->reset('senderName', 'senderPhone', 'senderEmail');
        }
    }

    /** Contractors with Normal workers, active or not. */
    #[Computed]
    public function contractorOptions(): Collection
    {
        return $this->contractorOptionsFor(
            Contractor::query()->whereIn('contractors.id', Worker::where('type', 'normal')->select('contractor_id')),
            $this->contractorSearch, $this->contractorId);
    }

    #[Computed]
    public function contractor(): ?Contractor
    {
        return $this->contractorId !== '' ? Contractor::find((int) $this->contractorId) : null;
    }

    /** The contractor's Normal workers that can be picked: the active ones, and the inactive ones when asked. */
    private function candidates(): HasMany
    {
        return $this->contractor->workerRecords()->where('type', 'normal')
            ->when(! $this->includeInactive, fn (Builder $q) => $q->where('status', 'active'));
    }

    /** The workers to choose from, a page at a time: active first, then the most urgent permit (no permit date on record: last). */
    #[Computed]
    public function workers(): LengthAwarePaginator
    {
        if (! $this->contractor) {
            return new LengthAwarePaginator([], 0, self::WORKERS_PER_PAGE);
        }

        $term = trim($this->search);

        return $this->candidates()
            ->when($term !== '', fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->where('name', 'like', "%{$term}%")
                ->orWhere('passport_no', 'like', "%{$term}%")
                ->orWhere('permit_no', 'like', "%{$term}%")))
            ->reorder()->orderByRaw("status <> 'active'")->orderByRaw('permit_expires_at is null')->orderBy('permit_expires_at')->orderBy('name')->orderBy('id')
            ->paginate(self::WORKERS_PER_PAGE);
    }

    /**
     * The open Special Pass (SpecialPass::isOpen) of the workers on this page, by worker ID: linked to the worker when picked.
     *
     * @return SupportCollection<int, SpecialPass>
     */
    #[Computed]
    public function specialPasses(): SupportCollection
    {
        return SpecialPass::openFor($this->workers->getCollection()->pluck('id'));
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

    /** Saved as a draft; workers of more than one nationality or year group as one draft each, once staff confirm ($split). */
    public function submit(bool $split = false)
    {
        $selectable = $this->contractor
            ? array_diff($this->candidates()->pluck('id')->all(), array_keys($this->unavailable))
            : [];
        // Typed the Malaysian way, it is checked as flux:phone would give it
        $this->senderPhone = PhoneNumber::international($this->senderPhone);

        $this->validate([
            'contractorId' => ['required', Rule::exists('contractors', 'id'), function (string $attribute, mixed $value, \Closure $fail) {
                if ($problem = PermitRenewal::contractorProblem($this->contractor)) {
                    $fail($problem);
                }
            }],
            'branch' => ['required', Rule::in(array_keys(VdrBatch::BRANCHES))],
            'workorderType' => ['required', Rule::in(array_keys(PermitRenewal::WORKORDER_TYPES))],
            'submittedAt' => ['required', 'date', 'before_or_equal:today'],
            'senderName' => ['required', 'string', 'max:255'],
            'senderIcNo' => ['nullable', 'string', 'max:20'],
            'senderPhone' => ['required', 'string', 'regex:'.PhoneNumber::INTERNATIONAL],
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
            'senderPhone.regex' => PhoneNumber::MESSAGE,
            'workerIds.*.in' => 'One of the selected workers can no longer be in this renewal. Check the list and try again.',
        ], [
            'contractorId' => 'contractor',
            'submittedAt' => 'date submitted',
            'workorderType' => 'workorder type',
            'senderIcNo' => 'sender IC no.',
            'senderPhone' => 'sender phone',
            'senderEmail' => 'sender email',
            'receiptNo' => 'official receipt no.',
        ]);

        $applications = $this->applications;
        if ($applications->count() > 1 && ! $split) {
            Flux::modal('renewal-split')->show();

            return null;
        }

        $by = auth()->user()->name;
        $submittedAt = Carbon::parse($this->submittedAt);

        $renewals = DB::transaction(function () use ($by, $submittedAt, $applications) {
            $renewals = $applications->map(fn (SupportCollection $workers) => $this->saveDraft($workers, $by, $submittedAt));

            foreach ($renewals as $group => $renewal) {
                $others = $renewals->except($group)->pluck('workorder_no');
                PermitRenewalLog::event($renewal, $renewal->workorderTypeLabel().' application received at the counter as a draft with '.$renewal->workers_count.' '.str('worker')->plural($renewal->workers_count).'.'
                    .($others->isNotEmpty() ? " Split by nationality and year of renewal ({$group}): the other workers are in ".$others->join(', ', ' and ').'.' : ''), $by);
            }

            return $renewals->values();
        });

        if ($renewals->count() > 1) {
            session()->flash('toast', "Saved {$renewals->count()} drafts, one for each nationality and year of renewal: ".$renewals->pluck('workorder_no')->join(', ', ' and ').'.');

            return $this->redirect(route('renewals.index', ['search' => $this->contractor->clab_id, 'stage' => 'draft']), navigate: true);
        }

        $renewal = $renewals->first();
        session()->flash('toast', "PLKS renewal {$renewal->workorder_no} ({$renewal->workorderTypeLabel()}) saved as a draft with {$renewal->workers_count} ".str('worker')->plural($renewal->workers_count).'.');

        return $this->redirect(route('renewals.show', $renewal), navigate: true);
    }

    /** A draft of these workers, with the application's details, documents and payment. */
    private function saveDraft(SupportCollection $workers, string $by, Carbon $submittedAt): PermitRenewal
    {
        $renewal = PermitRenewal::create([
            'workorder_no' => PermitRenewal::nextWorkorderNo($submittedAt),
            'workorder_type' => $this->typeFor($workers),
            'contractor_id' => $this->contractor->id,
            'branch' => $this->branch,
            'status' => 'draft',
            'submitted_at' => $submittedAt,
            // Whoever keys it in at the counter attends to it; its person in charge is whoever processes it (stepDone)
            'attending_officer' => $by,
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
        $renewal->addWorkers($workers);

        return $renewal;
    }

    public function render()
    {
        return view('livewire.renewals.create');
    }
}
