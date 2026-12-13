<?php

namespace App\Livewire\LocalTransfers;

use App\Livewire\Concerns\LocalTransferFigures;
use App\Models\LocalTransfer;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Local Transfer > Dashboard: the module on one screen. The key figures, workers moved each month, the
 * contractors receiving the most and the outsource transfers due back to CLAB soonest. Each links to
 * All local transfers (or the transfer), already filtered.
 */
#[Layout('layouts.app')]
#[Title('Local transfer dashboard')]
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

    /** @return list<array{label: string, count: int, url: string}> contractors that received the most workers, the last 12 months */
    #[Computed]
    public function topReceivers(): array
    {
        return LocalTransfer::where('local_transfers.status', 'completed')
            ->where('local_transfers.completed_at', '>=', today()->startOfMonth()->subMonths(11))
            ->join('contractors', 'contractors.id', '=', 'local_transfers.to_contractor_id')
            ->selectRaw('contractors.name, sum(local_transfers.workers_count) as total')
            ->groupBy('contractors.id', 'contractors.name')
            ->orderByDesc('total')->orderBy('contractors.name')->limit(6)->get()
            ->map(fn (LocalTransfer $row): array => [
                'label' => $row->name,
                'count' => (int) $row->total,
                'url' => route('local-transfers.index', ['search' => $row->name]),
            ])->all();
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
