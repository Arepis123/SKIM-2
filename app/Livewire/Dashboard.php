<?php

namespace App\Livewire;

use App\Models\Contractor;
use App\Models\LocalTransfer;
use App\Models\PermitRenewal;
use App\Models\VdrBatch;
use App\Models\Worker;
use Illuminate\Database\Eloquent\Builder;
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
     * as overdue (placeholder targets until CLAB confirms them), and the dashboard colour.
     */
    public const OPERATIONS = [
        'vdr' => ['model' => VdrBatch::class, 'label' => 'VDR', 'icon' => 'id-card-lanyard', 'color' => 'teal', 'overdue_after' => 90],
        'renewal' => ['model' => PermitRenewal::class, 'label' => 'Permit renewal', 'icon' => 'refresh-cw', 'color' => 'blue', 'overdue_after' => 14],
        'transfer' => ['model' => LocalTransfer::class, 'label' => 'Local transfer', 'icon' => 'arrow-left-right', 'color' => 'amber', 'overdue_after' => 10],
    ];

    #[Url(except: '30d')]
    public string $range = '30d';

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
     * An operation's applications, each with its workers_count. A VDR batch counts its workers from its
     * workers list, leaving out those who did not turn up on arrival (PTM).
     */
    private function applications(string $key): Builder
    {
        return $key === 'vdr'
            ? VdrBatch::withCount(['workers as workers_count' => fn (Builder $q) => $q->where('is_ptm', false)])
            : self::OPERATIONS[$key]['model']::query();
    }

    /** Workers whose application finished within [from, to]. */
    private function completedWorkers(string $key, array $period): int
    {
        return (int) $this->applications($key)->where('status', 'completed')
            ->whereBetween('completed_at', [$period[0]->toDateString(), $period[1]->toDateString()])
            ->get()->sum('workers_count');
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
            $this->applications($key)->where('status', 'completed')->whereBetween('completed_at', [$start->toDateString(), $end->toDateString()])
                ->get(['completed_at', 'workers_count'])
                ->each(function ($a) use (&$rows, $key) {
                    $rows[$a->completed_at->format('Y-m')][$key] += $a->workers_count;
                });
        }

        return array_values($rows);
    }

    /** Per operation: open applications by stage, overdue count, oldest open and average turnaround. */
    #[Computed]
    public function pipelines(): array
    {
        [$now] = $this->periods();

        return collect(self::OPERATIONS)->map(function (array $op, string $key) use ($now) {
            $model = $op['model'];
            $open = $this->applications($key)->open()->get(['status', 'workers_count', 'submitted_at']);
            $done = $model::where('status', 'completed')->whereBetween('completed_at', [$now[0]->toDateString(), $now[1]->toDateString()])->get(['submitted_at', 'completed_at']);

            $stages = [];
            foreach ($model::openStages() as $stage) {
                $inStage = $open->where('status', $stage);
                $stages[] = [
                    'label' => $model::STAGES[$stage]['label'],
                    'applications' => $inStage->count(),
                    'workers' => (int) $inStage->sum('workers_count'),
                ];
            }

            $ages = $open->map(fn ($a) => (int) $a->submitted_at->diffInDays(today()));

            return [
                ...$op,
                'open' => $open->count(),
                'open_workers' => (int) $open->sum('workers_count'),
                'stages' => $stages,
                'overdue' => $ages->filter(fn ($age) => $age > $op['overdue_after'])->count(),
                'oldest' => $ages->max(),
                'turnaround' => $done->isEmpty() ? null : (int) round($done->avg(fn ($a) => $a->submitted_at->diffInDays($a->completed_at))),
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
            ['label' => 'Contractor registrations pending approval', 'count' => Contractor::where('status', 'pending')->count(), 'color' => 'zinc'],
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

    /** Registered contractors (active or suspended) with the most active workers. */
    #[Computed]
    public function topContractors()
    {
        return Contractor::whereIn('status', ['active', 'suspended'])->withCount(['workerRecords as active_workers' => fn ($q) => $q->where('status', 'active')])
            ->orderByDesc('active_workers')->orderBy('name')->limit(5)->get();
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
