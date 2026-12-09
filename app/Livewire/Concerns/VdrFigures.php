<?php

namespace App\Livewire\Concerns;

use App\Models\VdrBatch;
use App\Models\VdrBatchWorker;
use App\Models\VdrWorkorder;
use Livewire\Attributes\Computed;

/**
 * The VDR key figures, shared by All VDRs and the VDR dashboard (both show them in the stat strip,
 * vdr/partials/stat-strip).
 */
trait VdrFigures
{
    /**
     * Places left in valid quotas, workers applied for this month, batches in progress and quotas expiring.
     *
     * @return array{placesLeft: int, openWorkorders: int, appliedThisMonth: int, batchesThisMonth: int, inProgress: int, drafts: int, expiring: int}
     */
    #[Computed]
    public function stats(): array
    {
        $open = VdrWorkorder::quotaState('open')->with('quota', 'act446Quota')->withCount('workers')->get();
        $monthStart = today()->startOfMonth()->toDateString();

        return [
            'placesLeft' => $open->sum(fn (VdrWorkorder $workorder) => $workorder->quotaLeft()),
            'openWorkorders' => $open->count(),
            'appliedThisMonth' => VdrBatchWorker::whereHas('batch', fn ($q) => $q->whereDate('submitted_at', '>=', $monthStart))->count(),
            'batchesThisMonth' => VdrBatch::whereDate('submitted_at', '>=', $monthStart)->count(),
            'inProgress' => VdrBatch::inProgress()->count(),
            'drafts' => VdrBatch::where('status', 'draft')->count(),
            'expiring' => VdrWorkorder::quotaState('expiring')->count(),
        ];
    }
}
