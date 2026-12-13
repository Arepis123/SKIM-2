<?php

namespace App\Livewire\Vdr;

use App\Livewire\Concerns\VdrFigures;
use App\Models\VdrBatch;
use App\Models\VdrBatchWorker;
use App\Models\VdrQuota;
use App\Models\VdrWorkorder;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * VDR > Dashboard: the module on one screen. The key figures, workers who arrived each month (and those who
 * did not turn up), batches at each stage, CLAB's quotas and the client quotas expiring soonest. Each links to
 * All VDRs or the Quota page, already filtered.
 */
#[Layout('layouts.app')]
#[Title('VDR dashboard')]
class Dashboard extends Component
{
    use VdrFigures;

    /** @return list<array{month: string, arrived: int, ptm: int}> workers who arrived each month and who did not turn up (PTM), the last 12 months */
    #[Computed]
    public function monthlyArrivals(): array
    {
        $start = today()->startOfMonth()->subMonths(11);
        $months = [];
        for ($month = $start->copy(); $month->lte(today()); $month->addMonth()) {
            $months[$month->format('Y-m')] = ['month' => $month->toDateString(), 'arrived' => 0, 'ptm' => 0];
        }

        // Counted per arrival day in the database: at most two rows a day (came, PTM)
        VdrBatchWorker::join('vdr_batches', 'vdr_batches.id', '=', 'vdr_batch_workers.vdr_batch_id')
            ->whereDate('vdr_batches.arrived_at', '>=', $start->toDateString())
            ->selectRaw('vdr_batches.arrived_at as day, vdr_batch_workers.is_ptm as is_ptm, count(*) as workers')
            ->groupBy('vdr_batches.arrived_at', 'vdr_batch_workers.is_ptm')
            ->toBase()->get()
            ->each(function (object $day) use (&$months): void {
                $key = substr($day->day, 0, 7);
                if (isset($months[$key])) {
                    $months[$key][$day->is_ptm ? 'ptm' : 'arrived'] += (int) $day->workers;
                }
            });

        return array_values($months);
    }

    /** @return list<array{label: string, count: int, url: string, badge: string}> batches still being worked on, at each stage */
    #[Computed]
    public function stageRows(): array
    {
        $counts = VdrBatch::inProgress()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return collect(VdrBatch::openStages())->map(fn (string $stage): array => [
            'label' => VdrBatch::STAGES[$stage]['label'],
            'count' => (int) ($counts[$stage] ?? 0),
            'url' => route('vdr.workorders.index', ['stage' => $stage]),
            'badge' => VdrBatch::STAGES[$stage]['color'],
        ])->all();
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
        return VdrWorkorder::quotaState('expiring')
            ->select('vdr_workorders.*')
            ->join('vdr_quotas', fn ($join) => $join->on('vdr_quotas.vdr_workorder_id', '=', 'vdr_workorders.id')->where('vdr_quotas.kind', 'client'))
            ->with('contractor', 'quota', 'act446Quota')
            ->withCount('workers')
            ->orderBy('vdr_quotas.expires_at')
            ->limit(6)
            ->get();
    }

    public function render(): View
    {
        return view('livewire.vdr.dashboard');
    }
}
