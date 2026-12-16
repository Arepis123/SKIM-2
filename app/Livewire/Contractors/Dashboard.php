<?php

namespace App\Livewire\Contractors;

use App\Models\Contractor;
use App\Models\Worker;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Contractor > Dashboard: the registered contractors on one screen. Every figure and row links to
 * All contractors (or the contractor), already filtered.
 */
#[Layout('layouts.app')]
#[Title('Contractor dashboard')]
class Dashboard extends Component
{
    /** @return array<string, int> contractors by status */
    #[Computed]
    public function statusCounts(): array
    {
        return Contractor::selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status')->all();
    }

    /**
     * suspended_for_permits: the suspended contractors with a worker's permit expired, whom SKIM suspends
     * (App\Console\Commands\SuspendContractorsWithExpiredPermits) and who can't be reactivated until it is renewed.
     *
     * @return array{total: int, active: int, suspended: int, suspended_for_permits: int, expiring: int, workers: int, employers: int}
     */
    #[Computed]
    public function stats(): array
    {
        $activeWorkers = fn () => Worker::where('workers.status', 'active');

        return [
            'total' => array_sum($this->statusCounts),
            'active' => $this->statusCounts['active'] ?? 0,
            'suspended' => $this->statusCounts['suspended'] ?? 0,
            'suspended_for_permits' => Contractor::where('status', 'suspended')->whereHas('workersWithExpiredPermits')->count(),
            'expiring' => Contractor::expiringSoon()->count(),
            'workers' => $activeWorkers()->count(),
            'employers' => $activeWorkers()->distinct()->count('workers.contractor_id'),
        ];
    }

    /** @return list<array{label: string, count: int, url: string, badge: string}> */
    #[Computed]
    public function statusRows(): array
    {
        return collect(Contractor::STATUSES)->map(fn (array $status, string $key): array => [
            'label' => $status['label'],
            'count' => $this->statusCounts[$key] ?? 0,
            'url' => route('contractors.index', ['status' => $key]),
            'badge' => $status['color'],
        ])->values()->all();
    }

    /** @return list<array{label: string, count: int, url: string, badge: string}> */
    #[Computed]
    public function membershipRows(): array
    {
        $counts = Contractor::selectRaw('membership_status, count(*) as total')->groupBy('membership_status')->pluck('total', 'membership_status');

        return collect(Contractor::MEMBERSHIP_STATUSES)->map(fn (array $status, string $key): array => [
            'label' => $status['label'],
            'count' => (int) ($counts[$key] ?? 0),
            'url' => route('contractors.index', ['membership' => $key]),
            'badge' => $status['color'],
        ])->values()->all();
    }

    /** @return list<array{label: string, count: int, url: string, badge: string}> by CIDB expiry date; "No expiry date" only when there are any */
    #[Computed]
    public function cidbRows(): array
    {
        return collect(Contractor::CIDB_STATUSES)
            ->map(fn (array $status, string $key): array => [
                'label' => $status['label'],
                'count' => Contractor::cidbStatus($key)->count(),
                'url' => route('contractors.index', ['cidb' => $key]),
                'badge' => $status['color'],
            ])
            ->reject(fn (array $row, string $key): bool => $key === 'unknown' && $row['count'] === 0)
            ->values()->all();
    }

    /** @return list<array{label: string, count: int, url: string}> contractors by CIDB grade, G1 first */
    #[Computed]
    public function gradeRows(): array
    {
        return Contractor::selectRaw('cidb_grade, count(*) as total')->groupBy('cidb_grade')->orderBy('cidb_grade')->get()
            ->map(fn (Contractor $row): array => [
                'label' => 'Grade '.$row->cidb_grade,
                'count' => (int) $row->total,
                'url' => route('contractors.index', ['grade' => $row->cidb_grade]),
            ])->all();
    }

    /** @return list<array{label: string, count: int, url: string}> the contractors with the most active workers */
    #[Computed]
    public function largestRows(): array
    {
        return Contractor::withActiveWorkerCount()
            ->orderByDesc('active_workers')->orderBy('contractors.name')->orderBy('contractors.id')->limit(7)->get()
            ->map(fn (Contractor $contractor): array => [
                'label' => $contractor->name,
                'count' => (int) $contractor->active_workers,
                'url' => route('contractors.show', $contractor),
            ])->all();
    }

    public function render(): View
    {
        return view('livewire.contractors.dashboard');
    }
}
