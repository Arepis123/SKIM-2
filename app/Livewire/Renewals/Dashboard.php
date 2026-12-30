<?php

namespace App\Livewire\Renewals;

use App\Livewire\Concerns\ListsPaymentsToRequest;
use App\Models\Contractor;
use App\Models\OutsourceRenewal;
use App\Models\OutsourceRenewalWorker;
use App\Models\PaymentRequest;
use App\Models\PermitRenewal;
use App\Models\PermitRenewalWorker;
use App\Models\Worker;
use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithoutUrlPagination;
use Livewire\WithPagination;

/**
 * Renewal > Dashboard, a tab each (TABS), each starting with the workorders whose FOMEMA, Lanjutan or green card payment
 * nobody has asked for yet (PaymentsToRequest; the user, 30 Dec 2026). PLKS renewal: the contractors with workers due
 * who have no FOMEMA request nor workorder yet, as it is asked for before there is one (fomemaContractors()); Normal
 * workers due for counter renewal (permit expired, or fewer than PermitRenewal::COUNTER_WITHIN_DAYS days left, and not in
 * a renewal yet), renewals at each stage and those to follow up, and the contractors with the most workers due: each
 * links to the list, already filtered, or starts a renewal. As the legacy renewal dashboard had: how long this year's
 * renewals took (TURNAROUND), and applications received each month, from e-CLAB and at the counter, and Special Pass
 * ones. Outsource renewal, every worker of which is CLAB's to see through: its figures (outsourceStats()), permits ending
 * each month and how far their workers are (permitMonths()), where the workers stand from due to their new contract
 * (journeyRows()), those closest to their permit's end (atRiskWorkers()), renewals to follow up, and the arrival batches
 * due, each opening a new renewal.
 */
#[Layout('layouts.app')]
#[Title('Renewal Dashboard')]
class Dashboard extends Component
{
    use ListsPaymentsToRequest, WithoutUrlPagination, WithPagination;

    /** How long a renewal received this year took, from the date submitted (closed ones are left out). */
    public const TURNAROUND = [
        'within_15' => ['label' => 'Completed within 15 days', 'color' => 'green'],
        'within_30' => ['label' => 'Completed in 16 to 30 days', 'color' => 'teal'],
        'over_30' => ['label' => 'Completed after 30 days', 'color' => 'amber'],
        'open' => ['label' => 'Not completed, 30 days or less', 'color' => 'sky'],
        'open_over_30' => ['label' => 'Not completed, over 30 days', 'color' => 'red'],
    ];

    /** Months, from this one, in the outsource chart of permits ending (after those already ended). */
    public const PERMIT_MONTHS = 6;

    /** How many of the outsource workers closest to their permit's end are listed. */
    public const AT_RISK_SHOWN = 8;

    /** Contractors to ask FOMEMA for on a page. */
    public const FOMEMA_CONTRACTORS_SHOWN = 8;

    /** The dashboard's tabs: the PLKS renewal and the outsource renewal. */
    public const TABS = ['plks', 'outsource'];

    #[Url(except: 'plks')]
    public string $tab = 'plks';

    /** What is typed to find a contractor to ask FOMEMA for (fomemaContractors()). */
    public string $fomemaSearch = '';

    public function mount(): void
    {
        $this->updatedTab();
    }

    /** A tab not on the dashboard (from an old or mistyped link) shows the PLKS renewal. */
    public function updatedTab(): void
    {
        if (! in_array($this->tab, self::TABS, true)) {
            $this->tab = 'plks';
        }
    }

    /** A tab each. */
    protected function paymentKinds(): array
    {
        return self::TABS;
    }

    /** Active Normal workers due for counter renewal and not in a renewal being worked on. */
    private function dueWorkers(): Builder
    {
        return PermitRenewal::dueWorkers(PermitRenewal::counterWindowEnd());
    }

    /** What is typed to find a contractor to ask FOMEMA for: from the first page. */
    public function updatedFomemaSearch(): void
    {
        $this->resetPage('fomemaPage');
    }

    /**
     * The contractors with workers due and no FOMEMA request nor workorder yet (PermitRenewal::dueForFomema(); the user,
     * 30 Dec 2026), found by fomemaSearch: with how many (due), those expired among them and the first permit to end
     * (earliest), which comes first.
     */
    #[Computed]
    public function fomemaContractors(): LengthAwarePaginator
    {
        $due = PermitRenewal::dueForFomema()->groupBy('workers.contractor_id')
            ->selectRaw('workers.contractor_id, count(*) as due, sum(case when workers.permit_expires_at < ? then 1 else 0 end) as expired, min(workers.permit_expires_at) as earliest', [today()->toDateString()]);
        $term = trim($this->fomemaSearch);

        return Contractor::query()->joinSub($due, 'due_workers', 'due_workers.contractor_id', '=', 'contractors.id')
            ->when($term !== '', fn (Builder $query) => $query->where(fn (Builder $q) => $q->where('contractors.name', 'like', "%{$term}%")->orWhere('contractors.clab_id', 'like', "%{$term}%")))
            ->select('contractors.id', 'contractors.name', 'contractors.clab_id', 'contractors.pic_name', 'contractors.phone', 'due_workers.due', 'due_workers.expired', 'due_workers.earliest')
            ->orderBy('due_workers.earliest')->orderByDesc('due_workers.due')->orderBy('contractors.name')
            ->paginate(self::FOMEMA_CONTRACTORS_SHOWN, pageName: 'fomemaPage');
    }

    /**
     * After the approval each worker goes on alone, so a renewal is counted at each stage some of its workers are at.
     *
     * With JIM once Lanjutan is paid (or it never had to be); before that, submitted and to be paid for.
     *
     * @return array{due: int, expired: int, in_approval: int, to_be_paid: int, with_jim: int, to_finish: int, to_collect: int, renewed: int}
     */
    #[Computed]
    public function stats(): array
    {
        $due = $this->dueWorkers()
            ->selectRaw('count(*) as due, sum(case when workers.permit_expires_at < ? then 1 else 0 end) as expired', [today()->toDateString()])
            ->toBase()->first();
        $stages = $this->stageCounts;
        $with = fn (Closure $workers): int => PermitRenewal::inProgress()->whereHas('workers', fn (Builder $w) => $w->where($workers))->count();

        return [
            'due' => (int) $due->due,
            'expired' => (int) $due->expired,
            'in_approval' => $stages['in_approval'] ?? 0,
            'to_be_paid' => $with(fn (Builder $w) => $w->where('stage', 'submitted')->where('without_lanjutan', false)),
            'with_jim' => $with(fn (Builder $w) => $w->where('stage', 'paid')->orWhere(fn (Builder $q) => $q->where('stage', 'submitted')->where('without_lanjutan', true))),
            'to_finish' => $with(fn (Builder $w) => $w->whereIn('stage', ['jim_received', 'gc_processed', 'tp_received', 'contractor_told'])),
            'to_collect' => $stages['contractor_told'] ?? 0,
            'renewed' => PermitRenewalWorker::where('outcome', 'renewed')->whereDate('jim_received_at', '>=', today()->startOfMonth()->toDateString())->count(),
        ];
    }

    /** @return array<string, int> renewals at each stage (PermitRenewal::stageCounts()) */
    #[Computed]
    public function stageCounts(): array
    {
        return PermitRenewal::stageCounts();
    }

    /** @return list<array{label: string, count: int, url: string, badge: string}> renewals still being worked on, at each stage; rejected ones to close off only while there are some */
    #[Computed]
    public function stageRows(): array
    {
        $counts = $this->stageCounts;

        return collect(PermitRenewal::openStages())->reject(fn (string $stage): bool => $stage === 'approval_rejected' && ! isset($counts[$stage]))->map(fn (string $stage): array => [
            'label' => PermitRenewal::STAGES[$stage]['label'],
            'count' => (int) ($counts[$stage] ?? 0),
            'url' => route('renewals.index', ['stage' => $stage]),
            'badge' => PermitRenewal::STAGES[$stage]['color'],
        ])->values()->all();
    }

    /** @return list<array{label: string, count: int, url: string}> renewals to follow up (PermitRenewal::FOLLOW_UPS) */
    #[Computed]
    public function followUpRows(): array
    {
        return collect(PermitRenewal::FOLLOW_UPS)->map(fn (string $label, string $key): array => [
            'label' => $label,
            'count' => PermitRenewal::followUp($key)->count(),
            'url' => route('renewals.index', ['followUp' => $key]),
        ])->values()->all();
    }

    /** @return list<array{label: string, count: int, badge: string}> renewals received this year by how long they took (TURNAROUND) */
    #[Computed]
    public function turnaroundRows(): array
    {
        $counts = array_fill_keys(array_keys(self::TURNAROUND), 0);

        // Counted per pair of dates in the database: a few hundred rows a year
        PermitRenewal::query()
            ->whereDate('submitted_at', '>=', today()->startOfYear()->toDateString())
            ->whereNotIn('status', ['rejected', 'closed'])
            ->selectRaw('submitted_at, completed_at, count(*) as total')
            ->groupBy('submitted_at', 'completed_at')
            ->toBase()->get()
            ->each(function (object $row) use (&$counts): void {
                $days = (int) Carbon::parse($row->submitted_at)->diffInDays($row->completed_at ? Carbon::parse($row->completed_at) : today());
                $key = match (true) {
                    ! $row->completed_at => $days > 30 ? 'open_over_30' : 'open',
                    $days <= 15 => 'within_15',
                    $days <= 30 => 'within_30',
                    default => 'over_30',
                };
                $counts[$key] += (int) $row->total;
            });

        return collect(self::TURNAROUND)->map(fn (array $meta, string $key): array => [
            'label' => $meta['label'],
            'count' => $counts[$key],
            'badge' => $meta['color'],
        ])->values()->all();
    }

    /**
     * Applications received each month, the last 12 months: from e-CLAB and at the counter, and the Special Pass ones
     * with their workers.
     *
     * @return list<array{month: string, eclab: int, counter: int, special_pass: int, special_pass_workers: int}>
     */
    #[Computed]
    public function monthlyApplications(): array
    {
        $start = today()->startOfMonth()->subMonths(11);
        $months = [];
        for ($month = $start->copy(); $month->lte(today()); $month->addMonth()) {
            $months[$month->format('Y-m')] = ['month' => $month->toDateString(), 'eclab' => 0, 'counter' => 0, 'special_pass' => 0, 'special_pass_workers' => 0];
        }

        // Counted per day received in the database
        PermitRenewal::query()
            ->whereDate('submitted_at', '>=', $start->toDateString())
            ->selectRaw("submitted_at as day, count(eclab_no) as eclab, count(*) - count(eclab_no) as counter,
                sum(case when workorder_type = 'special_pass' then 1 else 0 end) as special_pass,
                sum(case when workorder_type = 'special_pass' then workers_count else 0 end) as special_pass_workers")
            ->groupBy('submitted_at')
            ->toBase()->get()
            ->each(function (object $day) use (&$months): void {
                $key = substr((string) $day->day, 0, 7);
                if (isset($months[$key])) {
                    foreach (['eclab', 'counter', 'special_pass', 'special_pass_workers'] as $field) {
                        $months[$key][$field] += (int) $day->{$field};
                    }
                }
            });

        return array_values($months);
    }

    /** @return Collection<int, object{contractor: Contractor, due: int, expired: int, earliest: string}> the contractors with the most workers due */
    #[Computed]
    public function dueContractors(): Collection
    {
        $rows = $this->dueWorkers()
            ->selectRaw('workers.contractor_id, count(*) as due, sum(case when workers.permit_expires_at < ? then 1 else 0 end) as expired, min(workers.permit_expires_at) as earliest', [today()->toDateString()])
            ->groupBy('workers.contractor_id')
            ->orderByDesc('due')->orderBy('earliest')
            ->limit(8)
            ->toBase()->get();
        $contractors = Contractor::whereKey($rows->pluck('contractor_id'))->get(['id', 'name', 'clab_id'])->keyBy('id');

        return $rows->filter(fn (object $row) => $contractors->has($row->contractor_id))
            ->map(fn (object $row) => (object) [
                'contractor' => $contractors[$row->contractor_id],
                'due' => (int) $row->due,
                'expired' => (int) $row->expired,
                'earliest' => $row->earliest,
            ])->values();
    }

    /**
     * The outsource tab's figures: workers due (OutsourceRenewal::isDue()) and in no open renewal, those already
     * expired among them, renewals in approval, payment requests not paid yet (those approved, to pay, among them) and
     * what they come to, and permits renewed this month, as the ePass results came in.
     *
     * @return array{due: int, expired: int, in_approval: int, payments: int, to_pay: int, payment_total: float, renewed: int}
     */
    #[Computed]
    public function outsourceStats(): array
    {
        $due = OutsourceRenewal::dueWorkers()
            ->selectRaw('count(*) as due, sum(case when workers.permit_expires_at < ? then 1 else 0 end) as expired', [today()->toDateString()])
            ->toBase()->first();
        $payments = PaymentRequest::where('kind', 'outsource')->whereIn('status', PaymentRequest::OPEN_STAGES)
            ->selectRaw("count(*) as open, sum(case when status = 'approved' then 1 else 0 end) as to_pay, sum(total_amount) as total")
            ->toBase()->first();

        return [
            'due' => (int) $due->due,
            'expired' => (int) $due->expired,
            'in_approval' => OutsourceRenewal::where('status', 'in_approval')->count(),
            'payments' => (int) $payments->open,
            'to_pay' => (int) $payments->to_pay,
            'payment_total' => (float) $payments->total,
            'renewed' => OutsourceRenewalWorker::where('outcome', 'renewed')->whereDate('epass_received_at', '>=', today()->startOfMonth()->toDateString())->count(),
        ];
    }

    /**
     * Outsource workers at each step from due to their new contract (OutsourceRenewal::JOURNEY): each links to the
     * renewals at that step, or, for those due, to opening one. Those in a rejected renewal show only while there are some.
     *
     * @return list<array{label: string, count: int, url: ?string}>
     */
    #[Computed]
    public function journeyRows(): array
    {
        $edits = auth()->user()->canEdit('renewal');
        $lists = [
            'due' => $edits ? route('outsource-renewals.create') : null,
            'draft' => route('outsource-renewals.index', ['stage' => 'draft']),
            'fomema_started' => route('outsource-renewals.index', ['stage' => 'fomema']),
            'in_approval' => route('outsource-renewals.index', ['stage' => 'in_approval']),
            'rejected' => route('outsource-renewals.index', ['stage' => 'approval_rejected']),
            'fomema' => route('outsource-renewals.index', ['followUp' => 'fomema']),
            'held' => route('outsource-renewals.index', ['stage' => 'approved']),
            'fwcms' => route('outsource-renewals.index', ['stage' => 'approved']),
            'lanjutan' => route('outsource-renewals.index', ['stage' => 'submitted']),
            'epass' => route('outsource-renewals.index', ['stage' => 'paid']),
            'green_card' => route('outsource-renewals.index', ['stage' => 'epass_received']),
            'tp' => route('outsource-renewals.index', ['stage' => 'gc_processed']),
            'eclab' => route('outsource-renewals.index', ['stage' => 'tp_received']),
            'contract' => $edits && auth()->user()->canEdit('labour') ? route('labour.contracts', ['tab' => 'renewed']) : null,
        ];

        return collect(OutsourceRenewal::journeyCounts())->reject(fn (int $count, string $step): bool => $step === 'rejected' && $count === 0)->map(fn (int $count, string $step): array => [
            'label' => OutsourceRenewal::JOURNEY[$step],
            'count' => $count,
            'url' => $lists[$step],
        ])->values()->all();
    }

    /**
     * Outsource workers by the month their permit ends, from today to the end of the last of PERMIT_MONTHS months, after
     * those whose permit has already ended and who are not renewed: not in a renewal (waiting), in one (renewing), or
     * renewed, by the permit they were renewed from. Counted per day in the database.
     *
     * @return list<array{label: string, title: string, waiting: int, renewing: int, renewed: int}>
     */
    #[Computed]
    public function permitMonths(): array
    {
        $start = today()->startOfMonth();
        $end = $start->copy()->addMonthsNoOverflow(self::PERMIT_MONTHS)->subDay();
        $months = ['ended' => ['label' => 'Ended', 'title' => 'Permit already ended', 'waiting' => 0, 'renewing' => 0, 'renewed' => 0]];
        for ($month = $start->copy(); $month->lte($end); $month->addMonthNoOverflow()) {
            $months[$month->format('Y-m')] = ['label' => $month->format('M'), 'title' => 'Permit ending in '.$month->format('F Y'), 'waiting' => 0, 'renewing' => 0, 'renewed' => 0];
        }

        $add = function (Collection $days, string $series) use (&$months): void {
            foreach ($days as $day => $total) {
                $key = substr((string) $day, 0, 10) < today()->toDateString() ? 'ended' : substr((string) $day, 0, 7);
                if (isset($months[$key]) && ! ($key === 'ended' && $series === 'renewed')) {
                    $months[$key][$series] += (int) $total;
                }
            }
        };
        $add(OutsourceRenewal::eligibleWorkers()->whereDate('workers.permit_expires_at', '<=', $end->toDateString())
            ->groupBy('workers.permit_expires_at')->selectRaw('workers.permit_expires_at as day, count(*) as total')->toBase()->pluck('total', 'day'), 'waiting');
        $add(OutsourceRenewal::workersOnTheWay()->whereNull('outsource_renewal_workers.outcome')
            ->whereDate('outsource_renewal_workers.permit_expires_at', '<=', $end->toDateString())
            ->groupBy('outsource_renewal_workers.permit_expires_at')->selectRaw('outsource_renewal_workers.permit_expires_at as day, count(*) as total')->toBase()->pluck('total', 'day'), 'renewing');
        $add(OutsourceRenewalWorker::where('outcome', 'renewed')
            ->whereDate('permit_expires_at', '>=', today()->toDateString())->whereDate('permit_expires_at', '<=', $end->toDateString())
            ->groupBy('permit_expires_at')->selectRaw('permit_expires_at as day, count(*) as total')->toBase()->pluck('total', 'day'), 'renewed');

        return array_values($months);
    }

    /**
     * Outsource workers not renewed yet whose permit ends within OutsourceRenewal::AT_RISK_DAYS days or has ended: the
     * AT_RISK_SHOWN soonest, with where each stands and where to act (their renewal, or opening one for their batch),
     * and how many there are in all.
     *
     * @return array{total: int, workers: Collection<int, array{key: string, name: string, passport_no: ?string, step: string, ends_on: Carbon, url: ?string}>}
     */
    #[Computed]
    public function atRiskWorkers(): array
    {
        $by = today()->addDays(OutsourceRenewal::AT_RISK_DAYS)->toDateString();
        $notInRenewal = fn (): Builder => OutsourceRenewal::eligibleWorkers()->whereDate('workers.permit_expires_at', '<=', $by);
        $inRenewal = fn (): Builder => OutsourceRenewal::workersOnTheWay()->whereNull('outsource_renewal_workers.outcome')
            ->whereDate('outsource_renewal_workers.permit_expires_at', '<=', $by);
        $canOpen = auth()->user()->canEdit('renewal');

        $workers = $notInRenewal()->orderBy('workers.permit_expires_at')->limit(self::AT_RISK_SHOWN)
            ->get(['workers.id', 'workers.name', 'workers.passport_no', 'workers.permit_expires_at', 'workers.arrival_batch_no'])
            ->map(fn (Worker $worker): array => [
                'key' => 'worker-'.$worker->id, 'name' => $worker->name, 'passport_no' => $worker->passport_no,
                'step' => OutsourceRenewal::JOURNEY['due'], 'ends_on' => $worker->permit_expires_at,
                'url' => $canOpen ? route('outsource-renewals.create', $worker->arrival_batch_no ? ['batch' => $worker->arrival_batch_no] : []) : null,
            ])
            ->concat($inRenewal()->with('renewal:id,status')->orderBy('outsource_renewal_workers.permit_expires_at')->limit(self::AT_RISK_SHOWN)->get()
                ->map(fn (OutsourceRenewalWorker $worker): array => [
                    'key' => 'line-'.$worker->id, 'name' => $worker->name, 'passport_no' => $worker->passport_no,
                    'step' => OutsourceRenewal::JOURNEY[$worker->journeyStep()], 'ends_on' => $worker->permit_expires_at,
                    'url' => route('outsource-renewals.show', $worker->outsource_renewal_id),
                ]))
            ->sortBy(fn (array $worker) => $worker['ends_on']->toDateString())->take(self::AT_RISK_SHOWN)->values();

        return ['total' => $notInRenewal()->count() + $inRenewal()->count(), 'workers' => $workers];
    }

    /** @return list<array{label: string, count: int, url: string}> outsource renewals to follow up (OutsourceRenewal::FOLLOW_UPS) */
    #[Computed]
    public function outsourceFollowUpRows(): array
    {
        return collect(OutsourceRenewal::FOLLOW_UPS)->map(fn (string $label, string $key): array => [
            'label' => $label,
            'count' => OutsourceRenewal::followUp($key)->count(),
            'url' => route('outsource-renewals.index', ['followUp' => $key]),
        ])->values()->all();
    }

    /** Arrival batches with outsource workers due within OutsourceRenewal::DUE_WITHIN_MONTHS and in no open renewal, soonest first. */
    #[Computed]
    public function dueBatches(): Collection
    {
        return OutsourceRenewal::dueBatches()->take(8);
    }

    public function render(): View
    {
        return view('livewire.renewals.dashboard');
    }
}
