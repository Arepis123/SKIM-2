<?php

namespace Database\Seeders;

use App\Models\Contractor;
use App\Models\LocalTransfer;
use App\Models\VdrBatch;
use App\Models\Worker;
use App\Models\WorkerContract;
use App\Models\WorkerEmployment;
use Carbon\CarbonInterface;
use Illuminate\Database\Seeder;

/**
 * Each outsourced worker's contract (WorkerContract, the legacy contract_worker row), rebuilt from the outsource
 * local transfers and outsource VDR batches handed over. A contract ends early when the worker left the contractor
 * before its end: moved on or returned to CLAB (their next employment), or stopped working (their last change to an
 * inactive substatus). Runs last. Safe to run again on its own.
 */
class WorkerContractSeeder extends Seeder
{
    public function run(): void
    {
        WorkerContract::query()->delete();
        $clab = Contractor::clab();

        $transfers = LocalTransfer::with('workers')->where('worker_type', 'outsource')->where('status', 'completed')
            ->whereNotNull('contract_no')->where('to_contractor_id', '!=', $clab->id)->orderBy('completed_at')->get();
        foreach ($transfers as $transfer) {
            foreach ($transfer->workers as $worker) {
                $this->contract($worker, $transfer->to_contractor_id, $transfer->contract_no, $transfer->contractMonths(), $transfer->contract_starts_at,
                    $transfer->contract_ends_at, ['local_transfer_id' => $transfer->id], $transfer->completed_by);
            }
        }

        $batches = VdrBatch::with('workorder', 'workers.labourWorker')->whereNotNull('contract_no')->whereNotNull('handed_over_at')->orderBy('handed_over_at')->get();
        foreach ($batches as $batch) {
            foreach ($batch->workers->pluck('labourWorker')->filter() as $worker) {
                $this->contract($worker, $batch->workorder->contractor_id, $batch->contract_no, $batch->contractMonths(), $batch->contract_starts_at,
                    $batch->contract_ends_at, ['vdr_batch_id' => $batch->id], $batch->contract_generated_by);
            }
        }
    }

    /**
     * The worker's contract, ended early if they left the contractor before its end.
     *
     * @param  array{local_transfer_id?: int, vdr_batch_id?: int}  $source
     */
    private function contract(Worker $worker, int $contractorId, string $contractNo, int $months, CarbonInterface $startsAt, CarbonInterface $endsAt, array $source, ?string $by): void
    {
        $contract = WorkerContract::create([
            'contract_no' => $contractNo,
            'contractor_id' => $contractorId,
            'worker_id' => $worker->id,
            'period_months' => $months,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'created_by' => $by,
            'created_at' => $startsAt,
            'updated_at' => $startsAt,
        ] + $source);

        // Moved on, or returned to CLAB, before the end
        $next = WorkerEmployment::with('contractor', 'localTransfer')->where('worker_id', $worker->id)
            ->whereDate('started_at', '>', $startsAt)->whereDate('started_at', '<', $endsAt)
            ->orderBy('started_at')->first();
        if ($next) {
            $reference = $next->localTransfer ? " by {$next->localTransfer->reference_no}" : '';
            $contract->update(['ended_at' => $next->started_at, 'end_reason' => ($next->contractor->isClab() ? 'Returned to CLAB' : "Transferred to {$next->contractor->name}").$reference.'.']);

            return;
        }

        // Stopped working before the end
        if ($worker->status === 'inactive') {
            $change = $worker->statusChanges()->where('to_status', 'inactive')->first();
            $endedOn = $change?->changed_at->copy()->startOfDay();
            if ($endedOn && $endedOn->gt($startsAt) && $endedOn->lt($endsAt)) {
                $contract->update(['ended_at' => $endedOn, 'end_reason' => "No longer working: {$change->to_substatus}."]);
            }
        }
    }
}
