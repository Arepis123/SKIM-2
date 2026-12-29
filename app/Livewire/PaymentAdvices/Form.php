<?php

namespace App\Livewire\PaymentAdvices;

use App\Livewire\Concerns\SearchesContractors;
use App\Models\Contractor;
use App\Models\PaymentAdvice;
use App\Models\PaymentAdviceLine;
use App\Models\PermitRenewal;
use App\Models\VdrBatch;
use App\Models\Worker;
use App\Support\AdvisedWork;
use App\Support\PhoneNumber;
use App\Support\ReceiptFees;
use App\Support\VdrBiodata;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithoutUrlPagination;
use Livewire\WithPagination;

/**
 * Operation's payment advice, in Renewal or VDR (module): what a contractor is to pay for a PLKS renewal or a VDR batch.
 * SKIM fills in who is to pay and works out every fee (AdvisedWork): staff see them, but only key in whom it is for the
 * attention of, their phone and the remarks, and tick what the records don't say (its OPTIONS).
 *
 * Opened from an application (?renewal=ID, ?batch=ID) it is for that one. Before there is an application, staff choose
 * the contractor (?contractor=ID starts with it), then the workers to renew, from Labour; or for VDR, whose workers
 * aren't in SKIM yet, how many and from which country. Correcting one still waiting for payment (/{advice}/edit) changes
 * only the attention, phone and remarks; for anything else it is withdrawn and a new one issued. Finance have a form of
 * their own, where they key in any amount (Finance\PaymentAdvices\Form).
 */
#[Layout('layouts.app')]
class Form extends Component
{
    use SearchesContractors, WithoutUrlPagination, WithPagination;

    /** Workers listed on a page of the table. */
    private const WORKERS_PER_PAGE = 10;

    /** An AdvisedWork::PAYMENT_TYPES key, from the route. */
    #[Locked]
    public string $module;

    /** The advice being corrected, or null for a new one. */
    #[Locked]
    public ?int $editingId = null;

    /** The PLKS renewal or VDR batch it is for, or null when there is none yet. */
    #[Locked]
    public ?int $subjectId = null;

    /** Before there is an application. Null for a moment when the picker's x clears it. */
    public ?string $contractorId = '';

    /** What is typed in the contractor picker. */
    public string $contractorSearch = '';

    /** @var list<string> the workers to renew, before there is a renewal */
    public array $workerIds = [];

    public string $search = '';

    /** List the contractor's inactive Normal workers too, as on New renewal. */
    public bool $includeInactive = false;

    /** A VDR payment type (AdvisedWork::PAYMENT_TYPES), how many workers, and from which country, before there is a VDR batch. */
    public ?string $vdrType = null;

    public string $workersCount = '';

    public ?string $country = null;

    /** @var list<string> AdvisedWork::OPTIONS keys */
    public array $options = [];

    public string $attention = '';

    public ?string $phone = '';

    public string $remarks = '';

    public function mount(string $module, ?PaymentAdvice $advice = null): void
    {
        $this->module = $module;

        if ($advice?->exists) {
            abort_unless($advice->module === $module, 404);
            abort_unless($advice->canBeChangedInModuleBy(auth()->user()), 403, 'Only a payment advice still waiting for payment can be changed.');

            $this->fill([
                'editingId' => $advice->id, 'subjectId' => $advice->subject_id, 'attention' => (string) $advice->attention,
                'phone' => (string) $advice->phone, 'remarks' => (string) $advice->remarks,
            ]);

            return;
        }

        $id = (int) request()->query($module === 'vdr' ? 'batch' : 'renewal');
        if ($id > 0) {
            $this->subjectId = $id;
            abort_unless((bool) $this->subject, 404);

            // Issued, paid or ended since: its page says so
            if (! $this->subject->canIssueAdvice(auth()->user())) {
                $this->redirect($this->backUrl(), navigate: true);

                return;
            }
            $this->fillContact($this->subject->advisedContractor());
            $this->options = $module === 'renewal' && $this->subject->isSpecialPass() ? ['special_pass'] : [];
        } elseif ($contractor = $this->contractors()->find((int) request()->query('contractor'))) {
            $this->chooseContractor((string) $contractor->id);
        }
    }

    // ----- Whom and what it is for -----

    #[Computed]
    public function editing(): ?PaymentAdvice
    {
        return $this->editingId ? PaymentAdvice::with('lines', 'subject')->find($this->editingId) : null;
    }

    #[Computed]
    public function subject(): PermitRenewal|VdrBatch|null
    {
        return $this->subjectId === null ? null : ($this->module === 'vdr' ? VdrBatch::find($this->subjectId) : PermitRenewal::find($this->subjectId));
    }

    #[Computed]
    public function contractor(): ?Contractor
    {
        return $this->subject?->advisedContractor() ?? ($this->contractorId ? Contractor::find((int) $this->contractorId) : null);
    }

    /** Those who can apply: with Normal workers to renew, or for VDR the active ones. */
    private function contractors(): Builder
    {
        return $this->module === 'vdr'
            ? Contractor::where('status', 'active')
            : Contractor::whereIn('contractors.id', Worker::where('type', 'normal')->select('contractor_id'));
    }

    #[Computed]
    public function contractorOptions(): Collection
    {
        return $this->contractorOptionsFor($this->contractors(), $this->contractorSearch, (string) $this->contractorId);
    }

    /** Another contractor: another list of workers, and its person in charge. */
    public function updatedContractorId(): void
    {
        $this->chooseContractor((string) $this->contractorId);
    }

    private function chooseContractor(string $id): void
    {
        $this->contractorId = $id;
        $this->reset('workerIds', 'search', 'options', 'attention', 'phone');
        $this->resetPage();
        $this->resetValidation();
        unset($this->contractor, $this->picked);

        if ($this->contractor) {
            $this->fillContact($this->contractor);
        }
    }

    private function fillContact(Contractor $contractor): void
    {
        $phone = PhoneNumber::international($contractor->phone);

        $this->attention = (string) $contractor->pic_name;
        $this->phone = preg_match(PhoneNumber::INTERNATIONAL, $phone) ? $phone : '';
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedIncludeInactive(): void
    {
        $this->resetPage();
        if (! $this->includeInactive) {
            $this->workerIds = array_values(array_intersect($this->workerIds, $this->candidates()->pluck('id')->map(fn ($id): string => (string) $id)->all()));
            $this->followWorkers();
        }
    }

    public function updatedWorkerIds(): void
    {
        $this->followWorkers();
    }

    /** A Special Pass is needed once a permit has expired: ticked with the workers, for staff to change after. */
    private function followWorkers(): void
    {
        $this->resetValidation('workerIds');
        unset($this->picked);

        $needsPass = PermitRenewal::workorderTypeFor($this->picked->pluck('permit_expires_at'), today()) === 'special_pass';
        $this->options = [...array_diff($this->options, ['special_pass']), ...($needsPass ? ['special_pass'] : [])];
    }

    /** The contractor's Normal workers that can be picked: the active ones, and the inactive ones when asked. */
    private function candidates(): HasMany
    {
        return $this->contractor->workerRecords()->where('type', 'normal')
            ->when(! $this->includeInactive, fn (Builder $query) => $query->where('status', 'active'));
    }

    /** The workers to choose from, a page at a time, the most urgent permits first (as on New renewal). */
    #[Computed]
    public function workers(): LengthAwarePaginator
    {
        $term = '%'.trim($this->search).'%';

        return $this->candidates()
            ->when(trim($this->search) !== '', fn (Builder $query) => $query->where(fn (Builder $q) => $q
                ->where('name', 'like', $term)->orWhere('passport_no', 'like', $term)->orWhere('permit_no', 'like', $term)))
            ->reorder()->orderByRaw("status <> 'active'")->orderByRaw('permit_expires_at is null')->orderBy('permit_expires_at')->orderBy('name')->orderBy('id')
            ->paginate(self::WORKERS_PER_PAGE);
    }

    /** @return Collection<int, Worker> the workers picked, this contractor's only */
    #[Computed]
    public function picked(): Collection
    {
        return $this->contractor && $this->workerIds !== [] ? $this->candidates()->whereKey(array_map('intval', $this->workerIds))->get() : new Collection;
    }

    /**
     * Those of $ids who can't be on a new advice: in a renewal already, which has its own, or on an advice still waiting
     * for payment, so that no one is asked to pay twice.
     *
     * @param  list<int>  $ids
     * @return array<int, string> worker ID => why
     */
    public function unavailable(array $ids): array
    {
        $waiting = PaymentAdvice::withStatus('waiting')->whereNull('subject_id')
            ->whereHas('workers', fn (Builder $query) => $query->whereKey($ids))->with('workers:id')->get();

        return array_fill_keys(array_intersect($ids, PermitRenewal::workerIdsInOpenRenewals()), 'Already in a renewal')
            + $waiting->flatMap(fn (PaymentAdvice $advice) => $advice->workers->map(fn (Worker $worker): array => ['id' => $worker->id, 'why' => "On {$advice->advice_no}"]))
                ->whereIn('id', $ids)->pluck('why', 'id')->all();
    }

    /** What it is for, as far as it is known: null until staff have said. */
    #[Computed]
    public function work(): ?AdvisedWork
    {
        return match (true) {
            $this->subject !== null => $this->subject->advisedWork(),
            $this->contractor === null => null,
            $this->module === 'renewal' => $this->picked->isEmpty() ? null : AdvisedWork::ofWorkers($this->picked),
            ! $this->vdrType || ! $this->country || ! ctype_digit(trim($this->workersCount)) || (int) $this->workersCount < 1 => null,
            default => AdvisedWork::ofNewWorkers($this->vdrType, (int) $this->workersCount, $this->country),
        };
    }

    // ----- Shown -----

    /** The advice as it will be, for its fees; the one being corrected keeps its own. Null while SKIM can't work them out. */
    #[Computed]
    public function preview(): ?PaymentAdvice
    {
        if ($this->editing) {
            return $this->editing;
        }
        if (! $this->work || $this->work->problem()) {
            return null;
        }

        $lines = $this->work->lines($this->chosenOptions());
        $advice = new PaymentAdvice(PaymentAdvice::totals($lines) + [
            'payment_type' => $this->work->paymentType, 'workers_count' => $this->work->workersCount, 'country' => $this->work->country,
            'sst_percent' => ReceiptFees::current()->rate('sst_percent'),
        ]);

        return $advice->setRelation('lines', new Collection(array_map(
            fn (string $fee, array $line): PaymentAdviceLine => new PaymentAdviceLine(['fee' => $fee] + $line), array_keys($lines), $lines,
        )));
    }

    /** The contractor's other advices for this waiting for payment, in case one is for the same workers. */
    #[Computed]
    public function otherAdvices(): Collection
    {
        return $this->editing || ! $this->contractor ? new Collection
            : PaymentAdvice::withStatus('waiting')->where('contractor_id', $this->contractor->id)
                ->whereIn('payment_type', AdvisedWork::PAYMENT_TYPES[$this->module])->with('subject')->latest('number')->limit(3)->get();
    }

    /** @return list<string> the options ticked that go with these workers */
    private function chosenOptions(): array
    {
        return array_values(array_intersect($this->options, array_keys($this->work?->options() ?? [])));
    }

    /** Where it was opened from: the application, or the module's payment advices. */
    public function backUrl(): string
    {
        return match (true) {
            $this->subjectId === null => route($this->module === 'vdr' ? 'vdr.advices.index' : 'renewals.advices.index'),
            $this->module === 'vdr' => route('vdr.batches.show', ['batch' => $this->subjectId, 'tab' => 'documents']),
            default => route('renewals.show', ['renewal' => $this->subjectId, 'tab' => 'documents']),
        };
    }

    // ----- Saving -----

    public function submit(): void
    {
        abort_unless(auth()->user()->canEdit($this->module), 403);

        $this->phone = PhoneNumber::international($this->phone);
        $this->validate([
            'attention' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'regex:'.PhoneNumber::INTERNATIONAL],
            'remarks' => ['nullable', 'string', 'max:2000'],
        ] + ($this->editing || $this->subject ? [] : $this->applicationRules()), [
            'phone.regex' => PhoneNumber::MESSAGE,
            'contractorId.required' => 'Choose the contractor.',
            'contractorId.in' => 'Choose a contractor who can apply.',
            'vdrType.required' => 'Say whether it is VDR Outsource or Case-to-Case.',
            'workerIds.required' => 'Pick the workers to renew.',
        ], ['vdrType' => 'payment type', 'workersCount' => 'number of workers', 'country' => 'workers\' country', 'contractorId' => 'contractor']);

        $contact = ['attention' => trim($this->attention) ?: null, 'phone' => $this->phone ?: null, 'remarks' => trim($this->remarks) ?: null];

        if ($advice = $this->editing) {
            abort_unless($advice->canBeChangedInModuleBy(auth()->user()), 403, 'Only a payment advice still waiting for payment can be changed.');
            $advice->correctContact(...$contact);
            session()->flash('toast', "Payment advice {$advice->advice_no} saved.");
        } else {
            if (! $this->canBeIssued()) {
                return;
            }
            $advice = $this->issue($contact);
            session()->flash('toast', "Payment advice {$advice->advice_no} issued. Print it for the contractor.");
        }

        $this->redirect($this->backUrl(), navigate: true);
    }

    /** @return array<string, mixed> for what staff say when there is no application */
    private function applicationRules(): array
    {
        return ['contractorId' => ['required', Rule::in([(string) $this->contractors()->whereKey((int) $this->contractorId)->value('contractors.id')])]]
            + ($this->module === 'vdr'
                ? [
                    'vdrType' => ['required', Rule::in(AdvisedWork::PAYMENT_TYPES['vdr'])],
                    'workersCount' => ['required', 'integer', 'min:1', 'max:1000'],
                    'country' => ['required', Rule::in(VdrBiodata::COUNTRIES)],
                ]
                : ['workerIds' => ['required', 'array']]);
    }

    /** Whether nothing stands in the way; what does is shown on the form. */
    private function canBeIssued(): bool
    {
        if ($this->subject) {
            abort_unless($this->subject->canIssueAdvice(auth()->user()), 403, 'A payment advice can\'t be issued for it any more.');

            return true;
        }

        if ($this->module === 'renewal') {
            $taken = $this->unavailable($this->picked->modelKeys());
            if ($taken !== [] || $this->picked->count() !== count($this->workerIds)) {
                $this->addError('workerIds', $taken === [] ? 'Pick the workers again: some are no longer in the list.'
                    : $this->picked->find(array_key_first($taken))->name.' can\'t be on it: '.lcfirst(reset($taken)).'.');

                return false;
            }
        }

        return ! $this->contractorProblem() && ! $this->work->problem();
    }

    /** Why the contractor can't apply, so has nothing to pay for yet, or null. */
    public function contractorProblem(): ?string
    {
        return $this->module === 'renewal' && ! $this->editing ? PermitRenewal::contractorProblem($this->contractor) : null;
    }

    /** @param  array{attention: ?string, phone: ?string, remarks: ?string}  $contact */
    private function issue(array $contact): PaymentAdvice
    {
        $contractor = $this->contractor;

        return PaymentAdvice::issue($contact + [
            'payment_type' => $this->work->paymentType,
            'module' => $this->module,
            'issued_on' => today()->toDateString(),
            'contractor_id' => $contractor->id,
            'issued_to' => $contractor->name,
            'address' => implode("\n", $contractor->hqAddressLines()) ?: null,
            'workers_count' => $this->work->workersCount,
            'country' => $this->work->country,
        ], $this->work->lines($this->chosenOptions()), auth()->user(), $this->work->workerIds, $this->subject);
    }

    public function render(): View
    {
        return view('livewire.payment-advices.form')
            ->title($this->editing ? 'Edit Payment Advice '.$this->editing->advice_no : 'New Payment Advice');
    }
}
