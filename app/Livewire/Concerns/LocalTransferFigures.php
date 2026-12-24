<?php

namespace App\Livewire\Concerns;

use App\Models\LocalTransfer;
use App\Support\Turnaround;
use Livewire\Attributes\Computed;

/**
 * The Local Transfer key figures, shared by All local transfers and the Local Transfer dashboard
 * (both show them in the stat strip, local-transfers/partials/stat-strip).
 */
trait LocalTransferFigures
{
    /**
     * The stat strip: open transfers (waiting for approval or handover, and drafts to put right and send again),
     * workers moved lately and how long a transfer takes, counted in the database.
     *
     * @return array{requested: array{count: int, workers: int}, draft: int, approved: array{count: int, workers: int}, overdue: int, moved: int, moved_transfers: int, turnaround: ?int}
     */
    #[Computed]
    public function stats(): array
    {
        $open = LocalTransfer::open()->toBase()
            ->selectRaw('status, count(*) as transfers, sum(workers_count) as workers, sum(case when submitted_at < ? then 1 else 0 end) as overdue',
                [today()->subDays(LocalTransfer::OVERDUE_AFTER)])
            ->groupBy('status')->get()->keyBy('status');
        $recent = LocalTransfer::where('status', 'completed')->whereDate('completed_at', '>=', today()->subDays(29))->toBase()
            ->selectRaw('count(*) as transfers, sum(workers_count) as workers')->first();
        $waiting = fn (string $status) => ['count' => (int) ($open[$status]->transfers ?? 0), 'workers' => (int) ($open[$status]->workers ?? 0)];

        return [
            'requested' => $waiting('requested'),
            'draft' => $waiting('draft')['count'],
            'approved' => $waiting('approved'),
            'overdue' => (int) $open->sum('overdue'),
            'moved' => (int) $recent->workers,
            'moved_transfers' => (int) $recent->transfers,
            'turnaround' => Turnaround::averageDays(LocalTransfer::where('status', 'completed')->whereDate('completed_at', '>=', today()->subDays(89))),
        ];
    }

    /** @return array{total: int, overdue: int} completed outsource transfers whose workers are due back to CLAB soon, or overdue */
    #[Computed]
    public function dueBackCounts(): array
    {
        $ends = LocalTransfer::dueBackToClab()->pluck('contract_ends_at');

        return ['total' => $ends->count(), 'overdue' => $ends->filter(fn ($end) => $end->isPast())->count()];
    }
}
