<?php

namespace App\Livewire;

use App\Models\Contractor;
use App\Models\LocalTransfer;
use App\Models\PermitRenewal;
use App\Models\VdrBatch;
use App\Models\VdrBatchWorker;
use App\Models\Worker;
use App\Support\Turnaround;
use Carbon\CarbonInterface;
use Flux\Flux;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Management dashboard: CLAB's foreign construction workforce and the three worker operations
 * (VDR batches of new workers, permit renewals, local transfers) across Peninsular Malaysia.
 */
#[Layout('layouts.app')]
#[Title('Dashboard')]
class Dashboard extends Component
{
    public const RANGES = [
        '30d' => ['label' => 'Last 30 days', 'days' => 30],
        '90d' => ['label' => 'Last 90 days', 'days' => 90],
        '12m' => ['label' => 'Last 12 months', 'days' => 365],
    ];

    /**
     * The three operations: model, how many days an open application (a VDR batch) may take before it counts
     * as overdue (placeholder targets until CLAB confirms them; a counter renewal took 44 days at the median in
     * legacy), and the dashboard colour.
     */
    public const OPERATIONS = [
        'vdr' => ['model' => VdrBatch::class, 'label' => 'VDR', 'icon' => 'id-card-lanyard', 'color' => 'teal', 'overdue_after' => 90],
        'renewal' => ['model' => PermitRenewal::class, 'label' => 'Permit renewal', 'icon' => 'repeat-2', 'color' => 'blue', 'overdue_after' => 45],
        'transfer' => ['model' => LocalTransfer::class, 'label' => 'Local transfer', 'icon' => 'handshake', 'color' => 'amber', 'overdue_after' => 10],
    ];

    #[Url(except: '30d')]
    public string $range = '30d';

    public function mount(): void
    {
        if (session()->has('toast')) {
            Flux::toast(variant: 'success', text: session('toast'));
        }
    }

    public function updatedRange(): void
    {
        if (! array_key_exists($this->range, self::RANGES)) {
            $this->range = '30d';
        }
    }

    private function days(): int
    {
        return self::RANGES[$this->range]['days'] ?? 30;
    }

    /** [from, to] of the chosen period and of the one just before it. */
    private function periods(): array
    {
        $days = $this->days();
        $from = today()->subDays($days - 1);

        return [[$from, today()], [$from->copy()->subDays($days), $from->copy()->subDay()]];
    }

    /**
     * Workers whose application finished between $from and $to, per day they finished (day => workers), counted in
     * the database. The workers of a VDR batch finish one by one, each on the day their work permit (PLKS) was
     * printed; a permit renewal counts the permits JIM renewed.
     *
     * @return Collection<string, int>
     */
    private function completedWorkersByDay(string $key, CarbonInterface $from, CarbonInterface $to): Collection
    {
        $between = [$from->toDateString(), $to->toDateString()];

        $query = $key === 'vdr'
            ? VdrBatchWorker::whereBetween('plks_printed_at', $between)
                ->selectRaw('plks_printed_at as day, count(*) as workers')->groupBy('plks_printed_at')
            : self::OPERATIONS[$key]['model']::where('status', 'completed')->whereBetween('completed_at', $between)
                ->selectRaw('completed_at as day, sum('.($key === 'renewal' ? 'renewed_count' : 'workers_count').') as workers')->groupBy('completed_at');

        return $query->toBase()->pluck('workers', 'day')->map(fn ($workers) => (int) $workers);
    }

    /** Workers whose application finished within [from, to]. */
    private function completedWorkers(string $key, array $period): int
    {
        return $this->completedWorkersByDay($key, $period[0], $period[1])->sum();
    }

    /**
     * An operation's open applications per stage (status), counted in the database: applications, their workers,
     * how many are past the overdue target and when the oldest was submitted.
     *
     * @return Collection<string, object{applications: int, workers: int, overdue: int, oldest: string}>
     */
    private function openByStage(string $key): Collection
    {
        $model = self::OPERATIONS[$key]['model'];
        $overdueBefore = today()->subDays(self::OPERATIONS[$key]['overdue_after']);
        $stages = $model::open()->toBase()
            ->selectRaw('status, count(*) as applications, min(submitted_at) as oldest, sum(case when submitted_at < ? then 1 else 0 end) as overdue', [$overdueBefore])
            ->groupBy('status')->get()->keyBy('status');

        // A VDR batch's workers are counted from its list: neither those who did not turn up (PTM) or will get no PLKS,
        // nor those who have theirs, which completedWorkersByDay() counts. The other two keep a count.
        $workers = $key === 'vdr'
            ? VdrBatchWorker::join('vdr_batches', 'vdr_batches.id', '=', 'vdr_batch_workers.vdr_batch_id')
                ->whereNotIn('vdr_batches.status', VdrBatch::ENDED_STAGES)
                ->where('vdr_batch_workers.is_ptm', false)->whereNull(['vdr_batch_workers.plks_printed_at', 'vdr_batch_workers.no_plks_at'])
                ->selectRaw('vdr_batches.status, count(*) as workers')->groupBy('vdr_batches.status')->toBase()->pluck('workers', 'status')
            : $model::open()->selectRaw('status, sum(workers_count) as workers')->groupBy('status')->toBase()->pluck('workers', 'status');

        return $stages->map(fn (object $stage) => (object) [
            'applications' => (int) $stage->applications,
            'workers' => (int) ($workers[$stage->status] ?? 0),
            'overdue' => (int) $stage->overdue,
            'oldest' => $stage->oldest,
        ]);
    }

    /** Headline numbers, each compared with the previous period of the same length. */
    #[Computed]
    public function headline(): array
    {
        [$now, $before] = $this->periods();
        $compare = function (int $current, int $previous) {
            if ($previous === 0) {
                return null;
            }

            return (int) round(($current - $previous) / $previous * 100);
        };

        $stats = [];
        foreach (['vdr' => 'New workers in', 'renewal' => 'Permits renewed', 'transfer' => 'Workers transferred'] as $key => $label) {
            $current = $this->completedWorkers($key, $now);
            $stats[$key] = ['label' => $label, 'value' => $current, 'change' => $compare($current, $this->completedWorkers($key, $before))];
        }

        return [
            'workforce' => Worker::where('status', 'active')->count(),
            'contractors' => Contractor::where('status', 'active')->count(),
            ...$stats,
        ];
    }

    /** Workers completed per month for the last 12 complete months (the current month is partial), per operation. */
    #[Computed]
    public function movement(): array
    {
        $start = today()->startOfMonth()->subMonths(12);
        $end = today()->startOfMonth()->subDay();
        $rows = [];
        for ($m = $start->copy(); $m->lte($end); $m->addMonth()) {
            $rows[$m->format('Y-m')] = ['month' => $m->toDateString(), 'vdr' => 0, 'renewal' => 0, 'transfer' => 0];
        }

        foreach (array_keys(self::OPERATIONS) as $key) {
            foreach ($this->completedWorkersByDay($key, $start, $end) as $day => $workers) {
                $rows[substr($day, 0, 7)][$key] += $workers;
            }
        }

        return array_values($rows);
    }

    /**
     * Per operation: open applications by stage, overdue count, oldest open and average turnaround. A VDR batch is under
     * each stage its workers wait at (VdrBatch::stageCounts()), so its stages can add up to more than the batches open.
     */
    #[Computed]
    public function pipelines(): array
    {
        [$now] = $this->periods();

        return collect(self::OPERATIONS)->map(function (array $op, string $key) use ($now) {
            $model = $op['model'];
            $open = $this->openByStage($key);
            $atStage = $key === 'vdr' ? VdrBatch::stageCounts() : $open->map(fn (object $stage) => $stage->applications)->all();
            $done = $model::where('status', 'completed')->whereBetween('completed_at', [$now[0]->toDateString(), $now[1]->toDateString()]);

            $stages = [];
            foreach ($model::openStages() as $stage) {
                // Rejected in approval and still to close off is rare: shown only while there is one
                if ($stage === 'approval_rejected' && ! isset($atStage[$stage])) {
                    continue;
                }
                $stages[] = ['label' => $model::STAGES[$stage]['label'], 'applications' => $atStage[$stage] ?? 0];
            }

            $oldest = $open->pluck('oldest')->filter()->min();

            return [
                ...$op,
                'open' => $open->sum('applications'),
                'open_workers' => $open->sum('workers'),
                'stages' => $stages,
                'overdue' => $open->sum('overdue'),
                'oldest' => $oldest ? (int) Carbon::parse($oldest)->startOfDay()->diffInDays(today()) : null,
                'turnaround' => Turnaround::averageDays($done),
            ];
        })->all();
    }

    /** Things Management should know about now, most urgent first. */
    #[Computed]
    public function attention(): array
    {
        $in30 = today()->addDays(30)->toDateString();
        // Normal and outsourced workers alike: permits are the contractor's to renew
        $own = fn () => Worker::where('status', 'active');

        return [
            ['label' => 'Worker permits expired, not updated with CLAB', 'count' => $own()->whereDate('permit_expires_at', '<', today())->count(), 'color' => 'red'],
            ['label' => 'Contractors suspended', 'count' => Contractor::where('status', 'suspended')->count(), 'color' => 'red'],
            ['label' => 'Worker permits expiring in 30 days', 'count' => $own()->whereBetween('permit_expires_at', [today()->toDateString(), $in30])->count(), 'color' => 'amber'],
            ['label' => 'Worker passports expiring in 30 days', 'count' => Worker::where('status', 'active')->whereBetween('passport_expires_at', [today()->toDateString(), $in30])->count(), 'color' => 'amber'],
            ['label' => 'CLAB memberships expiring in 30 days', 'count' => Contractor::whereBetween('membership_expires_at', [today()->toDateString(), $in30])->count(), 'color' => 'amber'],
            ['label' => 'CIDB registrations expiring in 30 days', 'count' => Contractor::whereBetween('cidb_expires_at', [today()->toDateString(), $in30])->count(), 'color' => 'amber'],
        ];
    }

    /** Active workers by nationality, largest first. */
    #[Computed]
    public function nationalities(): array
    {
        return $this->share(Worker::where('status', 'active')->selectRaw('nationality as label, count(*) as total')->groupBy('nationality')->pluck('total', 'label')->all());
    }

    /** Active workers by the state of their contractor's HQ. */
    #[Computed]
    public function states(): array
    {
        return $this->share(Worker::where('workers.status', 'active')
            ->join('contractors', 'contractors.id', '=', 'workers.contractor_id')
            ->selectRaw('contractors.state as label, count(*) as total')->groupBy('contractors.state')->pluck('total', 'label')->all());
    }

    /** Doughnut slice colours, in order (Flux chart colour names; "Others" takes the last). */
    public const SLICE_COLORS = ['teal', 'blue', 'violet', 'amber', 'rose', 'cyan', 'indigo'];

    /** label => total, as rows with a share of the whole (%) and a slice colour, largest first, the tail folded into "Others". */
    private function share(array $totals, int $keep = 6): array
    {
        arsort($totals);
        $sum = array_sum($totals) ?: 1;
        $rows = array_slice($totals, 0, $keep, true);
        if (count($totals) > $keep) {
            $rows['Others'] = array_sum(array_slice($totals, $keep));
        }

        return collect($rows)->values()->map(fn ($total, $i) => [
            'label' => array_keys($rows)[$i],
            'total' => $total,
            'share' => round($total / $sum * 100),
            'color' => self::SLICE_COLORS[$i] ?? 'indigo',
        ])->all();
    }

    /** Registered contractors (active or suspended) with the most active workers, counted once per contractor. */
    #[Computed]
    public function topContractors()
    {
        return Contractor::whereIn('contractors.status', ['active', 'suspended'])->withActiveWorkerCount()
            ->orderByDesc('active_workers')->orderBy('contractors.name')->orderBy('contractors.id')->limit(5)->get();
    }

    public function greeting(): string
    {
        $hour = now()->hour;

        return match (true) {
            $hour < 12 => 'Good morning',
            $hour < 18 => 'Good afternoon',
            default => 'Good evening',
        }.', '.Str::before(auth()->user()->name, ' ');
    }

    /** "+12% vs previous 30 days" / "No change" / null when there is nothing to compare with. */
    public function changeText(?int $change): ?string
    {
        if ($change === null) {
            return null;
        }

        $span = $this->range === '12m' ? '12 months' : $this->days().' days';

        return ($change === 0 ? 'No change' : ($change > 0 ? '+' : '').$change.'%').' vs previous '.$span;
    }
}
