<?php

namespace App\Livewire\Concerns;

use App\Models\LocalTransfer;
use Livewire\Attributes\Computed;

/**
 * The Local Transfer key figures, shared by All local transfers and the Local Transfer dashboard
 * (both show them in the stat strip, local-transfers/partials/stat-strip).
 */
trait LocalTransferFigures
{
    /** The stat strip: open transfers, workers moved lately and how long a transfer takes. */
    #[Computed]
    public function stats(): array
    {
        $open = LocalTransfer::open()->get(['status', 'workers_count', 'submitted_at']);
        $recent = LocalTransfer::where('status', 'completed')->whereDate('completed_at', '>=', today()->subDays(29))->get(['workers_count']);
        $turnaround = LocalTransfer::where('status', 'completed')->whereDate('completed_at', '>=', today()->subDays(89))->get(['submitted_at', 'completed_at'])
            ->avg(fn ($t) => $t->submitted_at->diffInDays($t->completed_at));

        return [
            'requested' => $open->where('status', 'requested'),
            'approved' => $open->where('status', 'approved'),
            'overdue' => $open->filter(fn ($t) => $t->submitted_at->diffInDays(today()) > LocalTransfer::OVERDUE_AFTER)->count(),
            'moved' => (int) $recent->sum('workers_count'),
            'moved_transfers' => $recent->count(),
            'turnaround' => $turnaround === null ? null : (int) round($turnaround),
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
