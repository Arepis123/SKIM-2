<?php

namespace App\Livewire\Vdr;

use App\Livewire\Concerns\ListsPaymentsToRequest;
use App\Livewire\Concerns\VdrFigures;
use App\Models\ActivityLog;
use App\Models\VdrBatch;
use App\Models\VdrBatchWorker;
use App\Models\VdrQuota;
use App\Models\VdrWorkorder;
use App\Support\VdrProgress;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * VDR > Dashboard, a tab each (TABS). Overview is the module on one screen: the key figures, workers who arrived each
 * month (and those who did not turn up), batches at each stage, the payments still to be asked for, CLAB's quotas and the client quotas expiring or expired.
 * Each links to All VDRs or the Quota page, already filtered. Summary counts the workers' CVs, eVisas and PLKS,
 * processed, printed and not printed yet, by the date they were submitted and how long that took (VdrProgress), of the
 * batches applied for in the period chosen; its figures open Summary by Details, the workers themselves, exported as
 * CSV. Quota Approval CLAB and Majikan (the contractors' own) add up the valid quotas and list them.
 */
#[Layout('layouts.app')]
#[Title('VDR Dashboard')]
class Dashboard extends Component
{
    use ListsPaymentsToRequest, VdrFigures, WithPagination;

    /** The tabs, with the quota kind (VdrQuota::KINDS) of those about quotas. */
    public const TABS = [
        'overview' => ['label' => 'Overview'],
        'summary' => ['label' => 'Summary'],
        'details' => ['label' => 'Summary by Details'],
        'quota-clab' => ['label' => 'Quota Approval CLAB', 'quota' => 'clab'],
        'quota-majikan' => ['label' => 'Quota Approval Majikan', 'quota' => 'client'],
    ];

    #[Url(except: 'overview')]
    public string $tab = 'overview';

    /** Summary and its details: batches applied for in this period, a VdrProgress::periods() key. */
    #[Url(except: 'recent')]
    public string $period = 'recent';

    /** Details: which workers, a VdrProgress::FILTERS key, or all of them. */
    #[Url(except: '')]
    public string $show = '';

    /** Details: only those submitted on this date, from a row of the Summary. */
    #[Url(except: '')]
    public string $on = '';

    #[Url(except: '')]
    public string $search = '';

    public function mount(): void
    {
        // From an old or mistyped link
        $this->tab = isset(self::TABS[$this->tab]) ? $this->tab : 'overview';
        $this->period = isset($this->periods[$this->period]) ? $this->period : 'recent';
        $this->show = isset(VdrProgress::FILTERS[$this->show]) ? $this->show : '';
        $this->on = preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->on) && strtotime($this->on) && VdrProgress::step($this->show) ? $this->on : '';
    }

    public function updated(string $property): void
    {
        if ($property === 'show') {
            $this->reset('on');
        }
        if (in_array($property, ['tab', 'period', 'show', 'on', 'search'], true)) {
            $this->mount();
            $this->resetPage();
        }
    }

    protected function paymentKinds(): array
    {
        return ['vdr'];
    }

    public function clearFilters(): void
    {
        $this->reset('show', 'on', 'search');
        $this->resetPage();
    }

    /** @return array<string, string> */
    #[Computed]
    public function periods(): array
    {
        return VdrProgress::periods();
    }

    private function progress(): VdrProgress
    {
        return new VdrProgress($this->period);
    }

    /** @return array<string, int> Summary: see VdrProgress::figures() */
    #[Computed]
    public function figures(): array
    {
        return $this->progress()->figures();
    }

    /** Workers still waiting whose batch is not of the period chosen. */
    #[Computed]
    public function waitingOutside(): int
    {
        return $this->progress()->waitingOutside();
    }

    /** Summary: each date $step (a VdrProgress::STEPS key) was submitted on, see VdrProgress::byDate(). */
    public function submissions(string $step): SupportCollection
    {
        return $this->progress()->byDate($step);
    }

    /** The details of the workers a figure counts, in the period chosen, perhaps only those submitted $on a date. */
    public function detailsUrl(string $show, ?CarbonInterface $on = null, ?string $period = null): string
    {
        return route('vdr.dashboard', ['tab' => 'details', 'show' => $show]
            + (($period ??= $this->period) === 'recent' ? [] : ['period' => $period])
            + ($on ? ['on' => $on->toDateString()] : []));
    }

    /** Details: the workers with every date, by workorder. */
    #[Computed]
    public function workers(): LengthAwarePaginator
    {
        return $this->progress()->workers($this->show, $this->on, $this->search)->paginate(25);
    }

    /** Download the workers listed (all pages) as CSV, in the order shown; logged with what was chosen. */
    public function exportDetails(): StreamedResponse
    {
        $workers = $this->progress()->workers($this->show, $this->on, $this->search);
        $count = $workers->toBase()->getCountForPagination();
        $about = array_filter([
            $this->periods[$this->period], VdrProgress::FILTERS[$this->show] ?? null,
            $this->on !== '' ? "submitted on {$this->on}" : null, trim($this->search) !== '' ? 'search “'.trim($this->search).'”' : null,
        ]);
        ActivityLog::recordAction('exported', "VDR summary by details: {$count} ".str('worker')->plural($count).' (CSV), '.implode(', ', $about), module: 'vdr');
        $columns = $this->detailColumns();

        return response()->streamDownload(function () use ($workers, $columns) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // so Excel opens it as UTF-8
            fputcsv($out, ['No.', ...array_keys($columns)], escape: '');
            foreach ($workers->lazy(500) as $i => $worker) {
                fputcsv($out, [$i + 1, ...array_map(fn (callable $value) => $value($worker), array_values($columns))], escape: '');
            }
            fclose($out);
        }, 'vdr-summary-by-details-'.today()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv']);
    }

    /** @return array<string, callable(VdrBatchWorker): mixed> the CSV's columns after No.: heading => value */
    private function detailColumns(): array
    {
        $on = fn (?CarbonInterface $date) => $date?->format('Y-m-d');
        $days = fn (string $step) => fn (VdrBatchWorker $worker) => VdrProgress::countDay($worker, $step)['days'] ?? null;

        return [
            'Workorder no.' => fn (VdrBatchWorker $worker) => $worker->batch->workorder->workorder_no,
            'Contractor' => fn (VdrBatchWorker $worker) => $worker->batch->workorder->contractor->name,
            'CLAB ID' => fn (VdrBatchWorker $worker) => $worker->batch->workorder->contractor->clab_id,
            'Worker type' => fn (VdrBatchWorker $worker) => $worker->batch->workorder->workerTypeLabel(),
            'Batch no.' => fn (VdrBatchWorker $worker) => $worker->batch->batch_no,
            'Batch status' => fn (VdrBatchWorker $worker) => $worker->batch->stageLabel(),
            'Applied for' => fn (VdrBatchWorker $worker) => $on($worker->batch->submitted_at),
            'Worker' => fn (VdrBatchWorker $worker) => $worker->name,
            'Passport no.' => fn (VdrBatchWorker $worker) => $worker->passport_no,
            'Nationality' => fn (VdrBatchWorker $worker) => $worker->nationality,
            'Biodata type' => fn (VdrBatchWorker $worker) => $worker->biodataTypeLabel(),
            'Recruiter' => fn (VdrBatchWorker $worker) => $worker->recruiter?->name,
            'Quota approval no.' => fn (VdrBatchWorker $worker) => $worker->quota_approval_no,
            'FWCMS ref.' => fn (VdrBatchWorker $worker) => $worker->fwcms_ref,
            'CV submitted' => fn (VdrBatchWorker $worker) => $on($worker->batch->fwcms_submitted_at),
            'CV printed' => fn (VdrBatchWorker $worker) => $on($worker->cv_printed_at),
            'CV count day' => $days('cv'),
            'CV receipt' => fn (VdrBatchWorker $worker) => $worker->cv_receipt_no,
            'eVisa submitted' => fn (VdrBatchWorker $worker) => $on($worker->evisa_submitted_at),
            'eVisa printed' => fn (VdrBatchWorker $worker) => $on($worker->evisa_printed_at),
            'eVisa count day' => $days('evisa'),
            'Arrived' => fn (VdrBatchWorker $worker) => $worker->is_ptm ? 'PTM' : $on($worker->entry_date),
            'Submitted to JIM' => fn (VdrBatchWorker $worker) => $on(VdrProgress::submittedOn($worker, 'plks')),
            'PLKS printed' => fn (VdrBatchWorker $worker) => $worker->no_plks_at ? 'No PLKS' : $on($worker->plks_printed_at),
            'PLKS count day' => $days('plks'),
            'Green card processed' => fn (VdrBatchWorker $worker) => $on($worker->green_card_processed_at),
            'Green card received' => fn (VdrBatchWorker $worker) => $worker->no_green_card_at ? 'No green card' : $on($worker->green_card_received_at),
            'Proforma invoice' => fn (VdrBatchWorker $worker) => $worker->proforma_invoice,
            'Permit no.' => fn (VdrBatchWorker $worker) => $worker->plks_printed_at ? $worker->labourWorker?->permit_no : null,
        ];
    }

    /** @return array{quotas: int, total: int, used: int, balance: int} the valid quotas of $kind added up */
    public function quotaTotals(string $kind): array
    {
        return VdrQuota::totals($kind);
    }

    /** A quota tab: its valid quotas, expiring soonest first. */
    #[Computed]
    public function quotas(): LengthAwarePaginator
    {
        return VdrQuota::ofKind(self::TABS[$this->tab]['quota'] ?? 'clab')->valid()->withUsed()
            ->with('contractor', 'workorder.contractor')->orderBy('expires_at')->orderBy('id')->paginate(15);
    }

    /** @return list<array{month: string, arrived: int, ptm: int}> workers who arrived each month and who did not turn up (PTM), the last 12 months */
    #[Computed]
    public function monthlyArrivals(): array
    {
        $start = today()->startOfMonth()->subMonths(11);
        $months = [];
        for ($month = $start->copy(); $month->lte(today()); $month->addMonth()) {
            $months[$month->format('Y-m')] = ['month' => $month->toDateString(), 'arrived' => 0, 'ptm' => 0];
        }

        // Counted per day in the database: the day each arrived, or was said not to have turned up
        foreach (['arrived' => 'entry_date', 'ptm' => 'ptm_at'] as $what => $date) {
            VdrBatchWorker::whereDate($date, '>=', $start->toDateString())->selectRaw("{$date} as day, count(*) as workers")->groupBy($date)
                ->toBase()->get()
                ->each(function (object $day) use (&$months, $what): void {
                    $key = substr($day->day, 0, 7);
                    if (isset($months[$key])) {
                        $months[$key][$what] += (int) $day->workers;
                    }
                });
        }

        return array_values($months);
    }

    /** @return list<array{label: string, count: int, url: string, badge: string}> batches still being worked on, at each stage (VdrBatch::atStage()); rejected ones to close off only while there are some */
    #[Computed]
    public function stageRows(): array
    {
        $counts = VdrBatch::stageCounts();

        return collect(VdrBatch::openStages())->reject(fn (string $stage): bool => $stage === 'approval_rejected' && ! isset($counts[$stage]))->map(fn (string $stage): array => [
            'label' => VdrBatch::STAGES[$stage]['label'],
            'count' => $counts[$stage] ?? 0,
            'url' => route('vdr.workorders.index', ['stage' => $stage]),
            'badge' => VdrBatch::STAGES[$stage]['color'],
        ])->values()->all();
    }

    /** @return Collection<int, VdrQuota> CLAB's valid quotas with places left, expiring soonest first */
    #[Computed]
    public function clabQuotas(): Collection
    {
        return VdrQuota::ofKind('clab')->inState('open')->withUsed()->with('contractor')->orderBy('expires_at')->limit(6)->get();
    }

    /** @return Collection<int, VdrWorkorder> workorders whose quota expires within VdrQuota::EXPIRING_WITHIN days with places unused, soonest first */
    #[Computed]
    public function expiringWorkorders(): Collection
    {
        return $this->workordersByExpiry('expiring', 'asc', 6);
    }

    /** @return Collection<int, VdrWorkorder> workorders whose quota has expired, places unused or not, the latest first */
    #[Computed]
    public function expiredWorkorders(): Collection
    {
        return $this->workordersByExpiry('expired', 'desc', 5);
    }

    /** How many workorders have an expired quota: expiredWorkorders() lists only the latest. */
    #[Computed]
    public function expiredCount(): int
    {
        return VdrWorkorder::quotaState('expired')->count();
    }

    /** @return Collection<int, VdrWorkorder> the first $limit workorders whose quota is in $state, by its expiry date */
    private function workordersByExpiry(string $state, string $direction, int $limit): Collection
    {
        return VdrWorkorder::quotaState($state)
            ->select('vdr_workorders.*')
            ->join('vdr_quotas', fn ($join) => $join->on('vdr_quotas.vdr_workorder_id', '=', 'vdr_workorders.id')->where('vdr_quotas.kind', 'client'))
            ->with('contractor', 'quota', 'act446Quota')
            ->withCount('workers')
            ->orderBy('vdr_quotas.expires_at', $direction)
            ->orderBy('vdr_workorders.id', $direction)
            ->limit($limit)
            ->get();
    }

    public function render(): View
    {
        return view('livewire.vdr.dashboard');
    }
}
