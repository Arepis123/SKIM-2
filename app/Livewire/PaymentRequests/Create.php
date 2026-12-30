<?php

namespace App\Livewire\PaymentRequests;

use App\Livewire\Concerns\PicksWorkersByContractor;
use App\Livewire\Concerns\SearchesContractors;
use App\Models\Contractor;
use App\Models\GreenCardReplacement;
use App\Models\OutsourceRenewal;
use App\Models\OutsourceRenewalWorker;
use App\Models\PaymentRequest;
use App\Models\PermitRenewal;
use App\Models\PermitRenewalWorker;
use App\Models\VdrBatch;
use App\Models\VdrBatchWorker;
use App\Models\Worker;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithoutUrlPagination;
use Livewire\WithPagination;

/**
 * Renewal > Payment Requests > New (/payment-requests/create?type=…&for=…&renewal=…&contractor=…): what CLAB is to pay for
 * the workers ticked. A page, not a modal, as a batch is often 20 workers or more (the user, 23 Dec 2026). Which workers
 * can be ticked follows from the renewal's kind and the purpose (PaymentRequest::KINDS, PURPOSES):
 *
 * - Green card, PLKS or outsource: the money to pay CIDB with, for the workers of several applications at once, a card an
 *   application (groups()). It is transferred to who asks (the user, 30 Dec 2026).
 * - Green cards replaced outside a renewal (GreenCardReplacement): the same money, for every one waiting for it.
 * - Outsource otherwise: those of the renewal chosen.
 * - PLKS, Lanjutan: those who wait for it in every PLKS renewal, or in the one chosen.
 * - PLKS, FOMEMA: Normal workers of the contractors added, one or several (the user, 30 Dec 2026), straight from Labour as
 *   there is no renewal yet: a card a contractor (contractors()), with the ref. no. of what it paid for them in e-CLAB
 *   (paymentRefs), and its workers 10 a page, those ticked staying so on other pages. A contractor with none ticked is
 *   left out. Opened from a renewal whose workers were never asked for, those are ticked.
 *
 * Outsource, PLKS Lanjutan and replacement workers are a card a contractor (PicksWorkersByContractor). The amount is set,
 * one a worker, or each worker's own (PaymentRequest::amountsVary()), filled in by SKIM for a PLKS Lanjutan, a first PLKS
 * and a replacement. The requests SKIM will make, split at RM 50,000, show as the workers are ticked.
 *
 * VDR > Payment Requests > New (/vdr/payment-requests/create?for=…&batch=…; the user, 30 Dec 2026) is the same page for new
 * workers, normal and outsource alike: their FOMEMA, their first PLKS and their green card, a card a batch.
 */
#[Layout('layouts.app')]
#[Title('New Payment Request')]
class Create extends Component
{
    use PicksWorkersByContractor, SearchesContractors, WithoutUrlPagination, WithPagination;

    /** Normal workers listed on a page of the table (PLKS FOMEMA). */
    private const WORKERS_PER_PAGE = 10;

    /** Renewals the renewal picker offers. */
    private const RENEWAL_OPTIONS = 20;

    /** Applications with green cards to pay for that show at once, those ticked aside. */
    private const APPLICATIONS_SHOWN = 30;

    /** renewal or vdr (User::MODULES), from the route. */
    #[Locked]
    public string $module = 'renewal';

    /** A PaymentRequest::kindsIn() key of the module. */
    #[Url(as: 'type')]
    public string $kind = 'plks';

    /** A PaymentRequest::PURPOSES key. */
    #[Url(as: 'for')]
    public string $purpose = 'fomema';

    /**
     * The renewal whose workers are listed: an outsource one is needed; PLKS, all of them when none is chosen. For green
     * cards, the one (or the replacement) the page was opened from, ticked to start with. Null when the picker's x clears it.
     */
    #[Url(as: 'renewal', except: '')]
    public ?string $renewalId = '';

    /** The VDR batch the page was opened from: first in the list, its workers ticked to start with. */
    #[Locked]
    #[Url(as: 'batch', except: '')]
    public ?string $batchId = '';

    /** What is typed in the renewal picker. */
    public string $renewalSearch = '';

    /** The page the form was opened from: the renewal's, or the list. */
    #[Locked]
    public string $backUrl = '';

    /** One amount a worker (an outsource Lanjutan). */
    public string $amount = '';

    /** @var array<int|string, string|null> each worker's own amount, by the ID they are ticked by */
    public array $workerAmounts = [];

    // ----- Green cards, and VDR -----

    /** What is typed to find an application or a batch, or a worker in one. */
    public string $search = '';

    // ----- PLKS FOMEMA -----

    /** The contractor just picked, or the one the page is opened with: it gets a card, and the picker is free for the next. */
    #[Url(as: 'contractor', except: '')]
    public ?string $contractorId = '';

    public string $contractorSearch = '';

    /** @var list<int> the contractors added, the last one first. The Labour worker IDs ticked are in $ticks, by card (contractors()). */
    #[Locked]
    public array $contractorIds = [];

    /** @var array<string, string|null> the ref. no. of what each contractor paid in e-CLAB, by card: every contractor pays there (the user, 30 Dec 2026) */
    public array $paymentRefs = [];

    /** @var array<string, array{search: string, inactive: bool}> each card's list: what is typed to find a worker, and whether inactive ones show too */
    public array $lists = [];

    public function mount(string $module = 'renewal'): void
    {
        $this->module = $module;
        $kinds = PaymentRequest::kindsIn($module);
        $this->kind = isset($kinds[$this->kind]) ? $this->kind : array_key_first($kinds);
        $this->purpose = self::purposeOf($this->kind, $this->purpose);
        $leftOut = $this->isPlksFomema() ? PermitRenewal::find((int) $this->renewalId) : null;
        if ($this->isPlksFomema() || ! $this->renewal) {
            $this->renewalId = '';
        }
        $this->contractorId = (string) ($leftOut->contractor_id ?? $this->contractorId);
        if ($this->isPlksFomema() && Contractor::whereKey((int) $this->contractorId)->exists()) {
            $this->contractorIds = [(int) $this->contractorId];
        }
        $this->contractorId = '';

        $batch = $this->isForVdr() ? VdrBatch::find((int) $this->batchId) : null;
        $this->batchId = (string) $batch?->id;

        $this->backUrl = match (true) {
            $batch !== null => route('vdr.batches.show', ['batch' => $batch, 'tab' => 'payments']),
            $leftOut !== null => route('renewals.show', ['renewal' => $leftOut, 'tab' => 'payments']),
            $this->renewal instanceof OutsourceRenewal => route('outsource-renewals.show', ['renewal' => $this->renewal, 'tab' => 'payments']),
            $this->renewal instanceof PermitRenewal => route('renewals.show', ['renewal' => $this->renewal, 'tab' => 'payments']),
            $this->renewal instanceof GreenCardReplacement => route('green-cards.show', $this->renewal),
            default => PaymentRequest::pageIn($module, 'index'),
        };
        $this->startAfresh();
        if ($leftOut !== null && $this->purpose === 'fomema') {
            $this->tickLeftOut($leftOut);
        }
    }

    /** PLKS FOMEMA, from a renewal already open: its workers with no FOMEMA request yet start ticked. */
    private function tickLeftOut(PermitRenewal $renewal): void
    {
        foreach ($this->contractors->keys() as $key) {
            $this->ticks[$key] = PermitRenewalWorker::waitingForFomema()->where('permit_renewal_id', $renewal->id)->pluck('worker_id')->map(fn (int $id) => (string) $id)->all();
            $this->ticks[$key] = $this->selectableIds($key);
        }
    }

    // ----- What it is for -----

    public function updatedKind(): void
    {
        abort_unless(isset(PaymentRequest::kindsIn($this->module)[$this->kind]), 400);
        $this->purpose = self::purposeOf($this->kind, $this->purpose);
        $this->reset('renewalId', 'renewalSearch', 'contractorId', 'contractorSearch', 'contractorIds');
        $this->startAfresh();
    }

    /** $purpose if a request of $kind can be for it, else the first one it can be for. */
    private static function purposeOf(string $kind, string $purpose): string
    {
        $purposes = PaymentRequest::purposesFor($kind);

        return isset($purposes[$purpose]) ? $purpose : array_key_first($purposes);
    }

    /** A renewal chosen stays while it can be asked for: it is for one purpose after another. A PLKS FOMEMA request has none. */
    public function updatedPurpose(): void
    {
        abort_unless(isset(PaymentRequest::purposesFor($this->kind)[$this->purpose]), 400);
        unset($this->renewal);
        if ($this->isPlksFomema() || ! $this->renewal) {
            $this->reset('renewalId', 'renewalSearch');
        }
        $this->startAfresh();
    }

    public function updatedRenewalId(): void
    {
        $this->renewalId ??= '';
        $this->startAfresh();
    }

    /** Picked: added with a card of its own, on top. */
    public function updatedContractorId(): void
    {
        $id = (int) $this->contractorId;
        $this->reset('contractorId', 'contractorSearch');

        if ($this->isPlksFomema() && ! in_array($id, $this->contractorIds, true) && Contractor::whereKey($id)->exists()) {
            array_unshift($this->contractorIds, $id);
            unset($this->contractors);
            $this->startCard("c{$id}");
        }
    }

    public function removeContractor(int $id): void
    {
        $this->contractorIds = array_values(array_diff($this->contractorIds, [$id]));
        unset($this->ticks["c{$id}"], $this->paymentRefs["c{$id}"], $this->lists["c{$id}"], $this->contractors);
        $this->resetValidation();
    }

    /** A contractor's list, $path being "c12.search" or "c12.inactive": from its first page, and inactive workers out of it again are unticked too. */
    public function updatedLists(mixed $value, ?string $path = null): void
    {
        $key = str((string) $path)->before('.')->value();
        if (! $this->contractors->has($key)) {
            return;
        }

        $this->resetPage($key);
        if (str_ends_with((string) $path, '.inactive') && ! $this->lists[$key]['inactive']) {
            $this->ticks[$key] = $this->selectableIds($key);
        }
    }

    /** The workers' list for what is chosen now, with the amounts to offer and nothing left of the one before, but the contractors added. */
    private function startAfresh(): void
    {
        $this->resetValidation();
        $this->reset('ticks', 'search', 'workerAmounts', 'paymentRefs', 'lists');
        unset($this->renewal, $this->contractors, $this->workers, $this->groups);

        $amount = PaymentRequest::defaultAmount($this->purpose);
        $this->amount = $amount !== null ? number_format($amount, 2, '.', '') : '';
        if ($this->isForVdr()) {
            // An appeal is only for some of a batch
            $this->ticks = array_map(fn (array $group) => $group['renewal']->id === (int) $this->batchId && $this->purpose !== 'fomema_appeal' ? self::idsOf($group['workers']) : [], $this->groups);
            $this->workerAmounts = $this->purpose === 'lanjutan' ? $this->firstPermitAmounts() : [];

            return;
        }
        if ($this->isForGreenCards()) {
            $this->ticks = array_map(fn (array $group) => $group['renewal']->id === (int) $this->renewalId ? self::idsOf($group['workers']) : [], $this->groups);

            return;
        }
        if ($this->isPlksFomema()) {
            $this->contractors->keys()->each(fn (string $key) => $this->startCard($key));

            return;
        }
        if ($this->isForReplacements()) {
            $this->ticks = array_map(fn (array $group) => $group['workers']->where('id', (int) $this->renewalId)->map(fn (GreenCardReplacement $replacement) => (string) $replacement->id)->values()->all(), $this->groups);
            $this->workerAmounts = $this->workers->mapWithKeys(fn (GreenCardReplacement $replacement) => [$replacement->id => number_format($replacement->fee(), 2, '.', '')])->all();

            return;
        }
        // Every worker of an outsource renewal, unless FOMEMA's of several contractors
        $this->ticks = self::ticksFor($this->groups, $this->kind === 'outsource' && ! $this->isForFomema());

        if ($this->kind === 'plks' && $this->purpose === 'lanjutan') {
            $this->workerAmounts = $this->lanjutanAmounts();
        }
    }

    /** A contractor's card, with nobody ticked. */
    private function startCard(string $key): void
    {
        $this->ticks[$key] = [];
        $this->paymentRefs[$key] = '';
        $this->lists[$key] = ['search' => '', 'inactive' => false];
        $this->resetPage($key);
    }

    /** @return list<string> what $workers are ticked by */
    private static function idsOf(Collection $workers): array
    {
        return $workers->map(fn (Model $worker) => (string) $worker->id)->values()->all();
    }

    /** @return array<int, string> what Immigration charge for the first permit of each worker listed, by batch worker ID; '' where SKIM can't tell */
    private function firstPermitAmounts(): array
    {
        $known = [];

        return $this->workers->mapWithKeys(function (VdrBatchWorker $worker) use (&$known) {
            $outsource = $worker->batch->workorder->isOutsource();
            $key = $worker->nationality.'|'.(int) $outsource;
            $known[$key] ??= ($amount = PaymentRequest::firstPermitAmount($worker->nationality, $outsource)) !== null ? number_format($amount, 2, '.', '') : '';

            return [$worker->id => $known[$key]];
        })->all();
    }

    /** @return array<int, string> what Immigration charge for each worker listed, by renewal worker ID; '' where SKIM can't tell */
    private function lanjutanAmounts(): array
    {
        $known = [];

        return $this->workers->mapWithKeys(function (PermitRenewalWorker $worker) use (&$known) {
            $specialPass = $worker->renewal->isSpecialPass();
            $key = $worker->nationality.'|'.$worker->renewal_year.'|'.(int) $specialPass;
            $known[$key] ??= (string) (($amount = PaymentRequest::lanjutanAmount($worker->nationality, $worker->renewal_year, $specialPass)) !== null ? number_format($amount, 2, '.', '') : '');

            return [$worker->id => $known[$key]];
        })->all();
    }

    public function isForFomema(): bool
    {
        return in_array($this->purpose, PaymentRequest::FOMEMA_PURPOSES, true);
    }

    /** For new workers of VDR batches. */
    public function isForVdr(): bool
    {
        return $this->module === VdrBatch::MODULE;
    }

    /** For the workers of several renewals at once, the money transferred to who asks (PaymentRequest::isAdvance()). */
    public function isForGreenCards(): bool
    {
        return $this->purpose === 'green_card' && ! $this->isForReplacements() && ! $this->isForVdr();
    }

    /** For green cards replaced outside a renewal. */
    public function isForReplacements(): bool
    {
        return $this->kind === 'replacement';
    }

    /** Before there is a renewal, for contractors' Normal workers. */
    public function isPlksFomema(): bool
    {
        return $this->kind === 'plks' && $this->isForFomema();
    }

    // ----- Workers of renewals: outsource, PLKS Lanjutan, and green cards, replaced ones too -----

    /** The renewal chosen, still open; for green cards, open or not, or the replacement. */
    #[Computed]
    public function renewal(): OutsourceRenewal|PermitRenewal|GreenCardReplacement|null
    {
        if ($this->isForVdr()) {
            return null;
        }
        if ($this->isForReplacements()) {
            return GreenCardReplacement::find((int) $this->renewalId);
        }
        if ($this->isForGreenCards()) {
            return ($this->kind === 'plks' ? PermitRenewal::class : OutsourceRenewal::class)::find((int) $this->renewalId);
        }
        $renewal = (int) $this->renewalId ? $this->renewalsOpen()->find((int) $this->renewalId) : null;

        return $renewal instanceof OutsourceRenewal && ! $renewal->isOpen() ? null : $renewal;
    }

    /** @return Collection<int, OutsourceRenewal|PermitRenewal> up to RENEWAL_OPTIONS by workorder no., batch or contractor, the newest first, and the one chosen */
    #[Computed]
    public function renewalOptions(): Collection
    {
        $term = '%'.trim($this->renewalSearch).'%';
        $plks = $this->kind === 'plks';

        $options = $this->renewalsOpen()
            // Only those with a worker who waits for it
            ->when($plks, fn (Builder $query) => $query->whereIn('id', PermitRenewalWorker::waitingForLanjutan()->select('permit_renewal_id')))
            ->when(trim($this->renewalSearch) !== '', fn (Builder $query) => $query->where(fn (Builder $q) => $q->where('workorder_no', 'like', $term)
                ->when($plks, fn (Builder $q) => $q->orWhereHas('contractor', fn (Builder $contractor) => $contractor->where('name', 'like', $term)->orWhere('clab_id', 'like', $term)),
                    fn (Builder $q) => $q->orWhere('arrival_batch_no', 'like', $term))))
            ->latest('submitted_at')->latest('id')->limit(self::RENEWAL_OPTIONS)->get();

        return $this->renewal && ! $options->contains('id', $this->renewal->id) ? $options->prepend($this->renewal) : $options;
    }

    private function renewalsOpen(): Builder
    {
        return $this->kind === 'plks' ? PermitRenewal::query()->inProgress()->with('contractor') : OutsourceRenewal::query()->inProgress();
    }

    /** @return Collection<int, OutsourceRenewalWorker|PermitRenewalWorker|GreenCardReplacement|VdrBatchWorker> the renewals' or VDR batches' workers who can be on a request for the purpose chosen */
    #[Computed]
    public function workers(): Collection
    {
        return match (true) {
            // The batch the page was opened from first, then the latest
            $this->isForVdr() => VdrBatchWorker::waitingToBePaidFor($this->purpose)->with('batch.workorder.contractor')
                ->orderByRaw('vdr_batch_id = ? desc', [(int) $this->batchId])->latest('vdr_batch_id')->orderBy('name')->orderBy('id')->get(),
            $this->isPlksFomema() => collect(),
            $this->isForGreenCards() => $this->greenCardWorkers(),
            // Those the user opened first, then the latest
            $this->isForReplacements() => GreenCardReplacement::waitingForGreenCard()->with(PaymentRequest::GREEN_CARD_WITH[GreenCardReplacement::class])
                ->orderByRaw('created_by = ? desc', [auth()->user()->name])->latest('opened_at')->latest('id')->get(),
            $this->kind === 'plks' => PermitRenewalWorker::waitingForLanjutan()
                ->when($this->renewal, fn (Builder $query) => $query->where('permit_renewal_id', $this->renewal->id))
                ->with('renewal.contractor', 'paymentRequests')->orderBy('name')->orderBy('id')->get()
                ->filter(fn (PermitRenewalWorker $worker) => $worker->canBeInPaymentFor($this->purpose))->values(),
            $this->renewal !== null => $this->outsourceWorkers()->filter(fn (OutsourceRenewalWorker $worker) => $worker->canBeInPaymentFor($this->purpose))->values(),
            default => collect(),
        };
    }

    /**
     * The workers a card a contractor; green cards, a card an application, with the renewal, and named by its contractor
     * or its arrival batch; VDR, a card a batch, named by its contractor.
     *
     * @return array<string, array{name: string, workers: Collection<int, OutsourceRenewalWorker|PermitRenewalWorker|GreenCardReplacement|VdrBatchWorker>, renewal?: OutsourceRenewal|PermitRenewal|VdrBatch}>
     */
    #[Computed]
    public function groups(): array
    {
        if ($this->isForVdr()) {
            return $this->workers->groupBy(fn (VdrBatchWorker $worker) => "r{$worker->vdr_batch_id}")->map(fn (Collection $workers) => [
                'name' => $workers->first()->contractorName(),
                'workers' => $workers->values(),
                'renewal' => $workers->first()->batch,
            ])->all();
        }
        if (! $this->isForGreenCards()) {
            return self::byContractor($this->workers);
        }

        return $this->workers->groupBy(fn (OutsourceRenewalWorker|PermitRenewalWorker|GreenCardReplacement $w) => "r{$w->renewal->id}")
            ->map(fn (Collection $workers) => [
                'name' => $this->kind === 'plks' ? $workers->first()->renewal->contractor->name : $workers->first()->renewal->batchLabel().' · '.$workers->first()->renewal->nationality,
                'workers' => $workers->sortBy('name')->values(),
                'renewal' => $workers->first()->renewal,
            ])->all();
    }

    /** @return Collection<int, OutsourceRenewalWorker|PermitRenewalWorker|GreenCardReplacement> every worker of the kind waiting for their green card payment: those whose permit the user recorded first, then the latest */
    private function greenCardWorkers(): Collection
    {
        $worker = $this->kind === 'plks' ? PermitRenewalWorker::class : OutsourceRenewalWorker::class;
        $received = $worker::RESULT_STAGE;

        return $worker::waitingForGreenCard()->with(PaymentRequest::GREEN_CARD_WITH[$worker])
            ->orderByRaw("{$received}_by = ? desc", [auth()->user()->name])->latest("{$received}_at")->latest('id')->get();
    }

    /** @return array<string, array<string, mixed>> the applications that show for green cards, or the VDR batches (groups()): those ticked, and up to APPLICATIONS_SHOWN found by the search */
    public function shownApplications(): array
    {
        $term = mb_strtolower(trim($this->search));
        $shown = 0;

        return array_filter($this->groups, function (array $group, string $key) use ($term, &$shown) {
            $workorder = $this->isForVdr() ? $group['renewal']->batch_no.' '.$group['renewal']->workorder->workorder_no : $group['renewal']->workorder_no;
            $found = $term === '' || str_contains(mb_strtolower($group['name'].' '.$workorder), $term)
                || $group['workers']->contains(fn (Model $worker) => str_contains(mb_strtolower("{$worker->name} {$worker->passport_no} {$worker->new_passport_no} {$worker->contractorName()}"), $term));

            return ($found && $shown++ < self::APPLICATIONS_SHOWN) || ($this->ticks[$key] ?? []) !== [];
        }, ARRAY_FILTER_USE_BOTH);
    }

    /** An outsource FOMEMA checkup: the workers still before FWCMS, on no request, left out as not registered on FOMEMA yet. */
    #[Computed]
    public function unregistered(): int
    {
        if ($this->kind !== 'outsource' || $this->purpose !== 'fomema' || ! $this->renewal) {
            return 0;
        }

        return $this->outsourceWorkers()
            ->filter(fn (OutsourceRenewalWorker $w) => $w->isBeforeFwcms() && $w->fomema_registered_at === null && ! $w->hasPaymentFor('fomema'))->count();
    }

    /** @return Collection<int, OutsourceRenewalWorker> */
    private function outsourceWorkers(): Collection
    {
        return $this->renewal->loadMissing('workers.paymentRequests', 'workers.labourWorker.contractor', 'workers.contractor')->workers;
    }

    // ----- PLKS FOMEMA: contractors' Normal workers, once each has paid -----

    /** Contractors with Normal workers, active or not, but those added already. */
    #[Computed]
    public function contractorOptions(): EloquentCollection
    {
        return $this->contractorOptionsFor(
            Contractor::query()->whereIn('contractors.id', Worker::where('type', 'normal')->select('contractor_id'))->whereNotIn('contractors.id', $this->contractorIds),
            $this->contractorSearch, '');
    }

    /** @return Collection<string, Contractor> the contractors added, by the key of their card: 'c' and their ID */
    #[Computed]
    public function contractors(): Collection
    {
        $found = Contractor::findMany($this->contractorIds)->keyBy('id');

        return collect($this->contractorIds)->filter(fn (int $id) => $found->has($id))->mapWithKeys(fn (int $id) => ["c{$id}" => $found[$id]]);
    }

    /** @return Builder<Worker> a contractor's Normal workers: the active ones, and the inactive ones when asked */
    private function normalWorkers(string $key): Builder
    {
        return Worker::query()->where('type', 'normal')->where('contractor_id', $this->contractors[$key]->id)
            ->when(! $this->lists[$key]['inactive'], fn (Builder $query) => $query->where('status', 'active'));
    }

    /** A contractor's workers to choose from, a page at a time: active first, then the most urgent permit (no permit date on record: last). */
    public function normalWorkersPage(string $key): LengthAwarePaginator
    {
        $search = trim((string) $this->lists[$key]['search']);

        return $this->normalWorkers($key)
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $q) => $q->where('name', 'like', "%{$search}%")
                ->orWhere('passport_no', 'like', "%{$search}%")->orWhere('permit_no', 'like', "%{$search}%")))
            ->orderByRaw("status <> 'active'")->orderByRaw('permit_expires_at is null')->orderBy('permit_expires_at')->orderBy('name')->orderBy('id')
            ->paginate(self::WORKERS_PER_PAGE, pageName: $key);
    }

    /** @return Collection<int, PaymentRequest> the other requests on the e-CLAB payment typed, each with its workers on it (lines): SKIM can't tell how many it covers, so staff check */
    public function otherRequestsOn(string $key): Collection
    {
        $ref = trim((string) $this->paymentRefs[$key]);
        $onIt = fn (Builder|HasMany $lines) => $lines->where('eclab_payment_ref', $ref);

        return $ref === '' ? collect()
            : PaymentRequest::where('purpose', $this->purpose)->whereNotIn('status', PaymentRequest::DROPPED_STAGES)->whereHas('lines', $onIt)->with(['lines' => $onIt])->orderBy('id')->get();
    }

    /** @return list<string> the workers ticked of a contractor who can be still */
    private function selectableIds(string $key): array
    {
        $ids = array_map('strval', $this->ticks[$key] ?? []);
        $can = $ids === [] ? collect() : $this->normalWorkers($key)->whereKey(array_map('intval', $ids))
            ->whereIn('id', PaymentRequest::fomemaWorkers($this->purpose, $this->contractors[$key]->id)->select('workers.id'))->pluck('id')->flip();

        return array_values(array_filter($ids, fn (string $id) => isset($can[(int) $id])));
    }

    /** @return array<string, array{contractor: Contractor, amounts: array<int, float>, eclab_payment_ref: string}> what is asked for, by card: each contractor with workers ticked, for PaymentRequest::askForFomema() */
    private function askedFor(): array
    {
        $amounts = $this->amounts();

        return $this->contractors->filter(fn (Contractor $contractor, string $key) => ($this->ticks[$key] ?? []) !== [])
            ->map(fn (Contractor $contractor, string $key) => [
                'contractor' => $contractor,
                'amounts' => array_intersect_key($amounts, array_flip(array_map('intval', $this->ticks[$key]))),
                'eclab_payment_ref' => (string) $this->paymentRefs[$key],
            ])->all();
    }

    // ----- The requests -----

    /** @return list<string> the IDs ticked: Labour worker IDs for a PLKS FOMEMA request, else renewal or batch worker IDs */
    public function picked(): array
    {
        return $this->isPlksFomema()
            ? $this->contractors->keys()->flatMap(fn (string $key) => $this->ticks[$key] ?? [])->map(fn (int|string $id) => (string) $id)->unique()->values()->all()
            : $this->tickedIds();
    }

    public function amountsVary(): bool
    {
        return PaymentRequest::amountsVary($this->purpose, $this->kind);
    }

    /**
     * What the requests would be, as SKIM splits the workers ticked at RM 50,000 a request: how many workers of each
     * contractor are on each one, with its workers, fee and total.
     *
     * @return list<array{contractors: array<string, int>, count: int, fee: float, total: float}>
     */
    #[Computed]
    public function plan(): array
    {
        $amounts = $this->amounts();
        $fee = PaymentRequest::requestFee($this->purpose);
        $names = $this->isPlksFomema()
            ? $this->contractors->mapWithKeys(fn (Contractor $contractor, string $key) => array_fill_keys($this->ticks[$key] ?? [], $contractor->name))
            : $this->workers->mapWithKeys(fn (OutsourceRenewalWorker|PermitRenewalWorker|GreenCardReplacement|VdrBatchWorker $w) => [$w->id => $w->contractorName()]);

        return collect(PaymentRequest::split($amounts, $fee))->map(fn (array $ids) => [
            'contractors' => $names->only($ids)->countBy()->all(),
            'count' => count($ids),
            'fee' => $fee,
            'total' => round(array_sum(array_intersect_key($amounts, array_flip($ids))) + $fee, 2),
        ])->all();
    }

    /** What is left on the one request of a PLKS FOMEMA payment, for more workers: "room for 122 more workers", "RM 1,200.00 left". Null once it is split. */
    public function roomLeft(): ?string
    {
        if (! $this->isPlksFomema() || count($this->plan) !== 1) {
            return null;
        }
        $left = PaymentRequest::LIMIT - $this->plan[0]['total'];
        $set = PaymentRequest::setAmount($this->purpose, $this->kind);
        $more = $set ? (int) floor(round($left / $set, 4)) : 0;

        return $set ? 'room for '.($more ?: 'no').' more '.str('worker')->plural($more) : 'RM '.number_format($left, 2).' left';
    }

    /**
     * @return array<int, float> each worker ticked, in the list's order => their amount: the set one, the one keyed in for
     *                           every worker, or their own; 0 for one not keyed in
     */
    private function amounts(): array
    {
        $picked = $this->picked();
        $set = PaymentRequest::setAmount($this->purpose, $this->kind);
        $ids = $this->isPlksFomema() ? $picked : $this->workers->pluck('id')->map(fn (int $id) => (string) $id)->intersect($picked)->all();

        return collect($ids)->mapWithKeys(fn (string $id) => [(int) $id => round((float) match (true) {
            $set !== null => $set,
            $this->amountsVary() => $this->workerAmounts[$id] ?? 0,
            default => $this->amount,
        }, 2)])->all();
    }

    public function submit()
    {
        $most = PaymentRequest::LIMIT - PaymentRequest::requestFee($this->purpose);
        $picked = $this->picked();
        $this->validate([
            'kind' => ['required', Rule::in(array_keys(PaymentRequest::kindsIn($this->module)))],
            'purpose' => ['required', Rule::in(array_keys(PaymentRequest::purposesFor($this->kind)))],
            ...($this->isPlksFomema() ? $this->fomemaRules() : [
                'renewalId' => $this->kind === 'outsource' && ! $this->isForGreenCards() ? ['required', fn (string $attribute, mixed $value, Closure $fail) => $this->renewal ?: $fail('This renewal is no longer open. Choose another.')] : ['nullable'],
                ...$this->tickRules($this->workers),
            ]),
            'amount' => ! $this->amountsVary() && PaymentRequest::setAmount($this->purpose, $this->kind) === null ? ['required', 'numeric', 'gt:0', 'max:'.$most] : ['nullable'],
            ...($this->amountsVary() ? collect($picked)->mapWithKeys(fn (string $id) => ["workerAmounts.{$id}" => ['required', 'numeric', 'gt:0', 'max:'.$most]])->all() : []),
        ], [
            'renewalId.required' => 'Choose the renewal.',
            'contractorIds.required' => 'Add a contractor.',
            'ticks.*.*.in' => 'A worker ticked is on another request since. Reload the page and try again.',
            'workerAmounts.*.required' => 'Key in their amount.',
            'paymentRefs.*.required' => 'Key in the e-CLAB payment ref. no.',
        ], ['amount' => 'amount a worker', 'workerAmounts.*' => 'amount', 'paymentRefs.*' => 'e-CLAB payment ref. no.']);

        $by = auth()->user();
        $requests = match (true) {
            $this->isForVdr() => PaymentRequest::askForVdr($by, $this->purpose, $picked, $this->amounts()),
            $this->isPlksFomema() => PaymentRequest::askForFomema($by, $this->purpose, array_values($this->askedFor())),
            $this->isForGreenCards() => PaymentRequest::askForGreenCards($by, $this->kind, $picked),
            $this->isForReplacements() => PaymentRequest::askForGreenCards($by, $this->kind, $picked, $this->amounts()),
            $this->kind === 'plks' => PermitRenewal::requestPayment($by, $this->purpose, $this->amounts()),
            default => $this->renewal->requestPayment($by, $this->purpose, $this->amounts()),
        };

        session()->flash('toast', $requests->count() === 1
            ? "Payment request {$requests->first()->reference_no} ({$requests->first()->amountLabel()}) sent for approval."
            : "{$requests->count()} payment requests sent for approval, as one is at most RM ".number_format(PaymentRequest::LIMIT).': '.$requests->pluck('reference_no')->join(', ', ' and ').'.');

        return $this->redirect($requests->count() === 1 ? $requests->first()->page() : PaymentRequest::pageIn($this->module, 'index'), navigate: true);
    }

    /**
     * A PLKS FOMEMA request: for each contractor with workers ticked, those still free to be on one, each with an amount,
     * and the ref. no. of what it paid for them.
     *
     * @return array<string, list<mixed>>
     */
    private function fomemaRules(): array
    {
        $rules = [
            'contractorIds' => ['required'],
            'ticks' => ['array', fn (string $attribute, mixed $value, Closure $fail) => $this->contractorIds === [] || $this->picked() !== [] ?: $fail('Tick at least one worker.')],
        ];

        foreach ($this->askedFor() as $key => $asked) {
            $rules["ticks.{$key}"] = ['array',
                fn (string $attribute, mixed $value, Closure $fail) => count($this->selectableIds($key)) === count($this->ticks[$key])
                    ?: $fail('A worker ticked is on another request since. Reload the page and try again.'),
                fn (string $attribute, mixed $value, Closure $fail) => ($names = $this->withoutAmount($asked['amounts']))->isEmpty()
                    ?: $fail('Key in the amount of '.$names->join(', ', ' and ').'.')];
            $rules["paymentRefs.{$key}"] = ['required', 'string', 'max:50'];
        }

        return $rules;
    }

    /**
     * @param  array<int, float>  $amounts  by worker ID
     * @return Collection<int, string> the names of those ticked for an appeal with no amount yet, on any page of the list
     */
    private function withoutAmount(array $amounts): Collection
    {
        $ids = $this->amountsVary() ? array_keys(array_filter($amounts, fn (float $amount) => $amount <= 0)) : [];

        return $ids === [] ? collect() : Worker::whereKey($ids)->orderBy('name')->pluck('name');
    }

    public function render(): View
    {
        return view('livewire.payment-requests.create');
    }
}
