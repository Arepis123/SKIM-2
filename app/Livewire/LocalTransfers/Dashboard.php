<?php

namespace App\Livewire\LocalTransfers;

use App\Livewire\Concerns\LocalTransferFigures;
use App\Models\Contractor;
use App\Models\LocalTransfer;
use App\Models\Worker;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Local Transfer > Dashboard: the module on one screen. The key figures, workers moved each month, the workers
 * held by CLAB and the outsource transfers due back to CLAB soonest. Each links to All local transfers (or the
 * transfer), or for the workers held by CLAB to Labour > Workers, already filtered.
 */
#[Layout('layouts.app')]
#[Title('Local Transfer Dashboard')]
class Dashboard extends Component
{
    use LocalTransferFigures;

    /** @return list<array{month: string, workers: int, normal: int, outsource: int}> workers transferred each month, the last 12 months */
    #[Computed]
    public function monthlyWorkers(): array
    {
        $start = today()->startOfMonth()->subMonths(11);
        $months = [];
        for ($month = $start->copy(); $month->lte(today()); $month->addMonth()) {
            $months[$month->format('Y-m')] = ['month' => $month->toDateString(), 'workers' => 0, 'normal' => 0, 'outsource' => 0];
        }

        // Summed per day and worker type in the database: at most a row per day for each type
        LocalTransfer::where('status', 'completed')->where('completed_at', '>=', $start)
            ->selectRaw('completed_at, worker_type, sum(workers_count) as workers')->groupBy('completed_at', 'worker_type')
            ->toBase()->get()
            ->each(function (object $day) use (&$months): void {
                $row = &$months[substr($day->completed_at, 0, 7)];
                $row['workers'] += (int) $day->workers;
                $row[$day->worker_type === 'outsource' ? 'outsource' : 'normal'] += (int) $day->workers;
            });

        return array_values($months);
    }

    /**
     * Active workers CLAB holds now (returned to CLAB, waiting for a new contractor), by worker type. Each row opens
     * Labour > Workers with the same filters, for those who open Labour.
     *
     * @return list<array{label: string, count: int, url: ?string}>
     */
    #[Computed]
    public function heldByClab(): array
    {
        $counts = Worker::query()
            ->join('contractors', 'contractors.id', '=', 'workers.contractor_id')
            ->where('contractors.clab_id', Contractor::CLAB_ID)
            ->where('workers.status', 'active')
            ->selectRaw('workers.type, count(*) as total')->groupBy('workers.type')
            ->pluck('total', 'type');
        $opensLabour = auth()->user()->can('module', 'labour');

        return collect(Worker::TYPES)->map(fn (string $label, string $type): array => [
            'label' => $label,
            'count' => (int) ($counts[$type] ?? 0),
            'url' => $opensLabour ? route('labour.workers', ['clab' => 1, 'status' => 'active', 'type' => $type]) : null,
        ])->values()->all();
    }

    /** @return Collection<int, LocalTransfer> the outsource transfers due back to CLAB soonest (overdue first) */
    #[Computed]
    public function dueBackSoonest(): Collection
    {
        return LocalTransfer::dueBackToClab()->with('toContractor')->orderBy('contract_ends_at')->limit(6)->get();
    }

    public function render(): View
    {
        return view('livewire.local-transfers.dashboard');
    }
}
