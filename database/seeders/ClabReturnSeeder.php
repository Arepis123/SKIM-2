<?php

namespace Database\Seeders;

use App\Models\ApprovalFlow;
use App\Models\ApprovalRequest;
use App\Models\Contractor;
use App\Models\LocalTransfer;
use App\Models\User;
use App\Models\Worker;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * CLAB's own record (Contractor::CLAB_ID) and the workers it holds, and the 13-year limit.
 *
 * Returns to CLAB by local transfer: three Normal workers five months ago (two of them placed with a new contractor
 * three weeks ago), two outsourced workers six weeks ago before their contract ended, and one worker past the
 * 13-year limit, approved and waiting for the handover. One of the outsourced workers CLAB holds is going to a new
 * contractor: approved, the contract still to be generated.
 *
 * The 13-year limit: two Normal workers entered over 13 years ago and four reach the limit within the year.
 *
 * Runs after VdrSeeder and before WorkerContractSeeder (which ends the returned workers' contracts). Safe to run
 * again on its own: the returns are made once (while CLAB has no transfers), and so are the aged workers (while
 * no one entered over 12 years ago).
 */
class ClabReturnSeeder extends Seeder
{
    /** Positions in the list of eligible workers, and how far past 13 years (negative) or short of it their entry is, in months. */
    private const AGED = [17 => -2, 211 => -1, 333 => 9, 452 => 6, 571 => 3, 690 => 1];

    private Contractor $clab;

    private User $requester;

    private User $management;

    public function run(): void
    {
        mt_srand(1300);
        $this->clab = Contractor::clab();
        $this->requester = User::where('email', 'aida.kamaruddin@example.com')->first() ?? User::where('role', User::ROLE_STAFF)->firstOrFail();
        $this->management = User::approvers()->firstOrFail();

        $aged = $this->ageWorkers();

        if (LocalTransfer::where('from_contractor_id', $this->clab->id)->orWhere('to_contractor_id', $this->clab->id)->exists()) {
            return;
        }

        // Normal workers the contractor no longer needs; two of them go to a new contractor
        $normal = $this->eligible('normal')->groupBy('contractor_id')->first(fn (Collection $workers) => $workers->count() >= 5)->take(3);
        $returned = $this->completed($normal, $this->clab, 'normal', today()->subMonths(5), 'The project has ended and the contractor has no work for them.');
        $newContractor = $this->activeContractors()->first(fn (Contractor $contractor) => $contractor->id !== $returned->from_contractor_id);
        $this->completed($normal->take(2)->map->fresh(), $newContractor, 'normal', today()->subWeeks(3), "Workers needed at the contractor's new site.");

        // Outsourced workers returned before their contract ended; one is going to a new contractor
        $busy = LocalTransfer::workerIdsInOpenTransfers();
        $stillPlaced = fn (LocalTransfer $transfer) => $transfer->workersOnContract()->whereNotIn('id', $busy)->values();
        $placed = LocalTransfer::where('worker_type', 'outsource')->where('status', 'completed')
            ->where('to_contractor_id', '!=', $this->clab->id)
            ->whereBetween('completed_at', [today()->subMonths(11)->toDateString(), today()->subMonths(4)->toDateString()])
            ->orderBy('completed_at')->get()
            ->first(fn (LocalTransfer $transfer) => $stillPlaced($transfer)->count() >= 2);
        if ($placed) {
            $outsourced = $stillPlaced($placed)->take(2);
            $this->completed($outsourced, $this->clab, 'outsource', today()->subWeeks(6), 'The contractor asked to end the placement early: the project was suspended.');
            $taker = $this->activeContractors()->first(fn (Contractor $contractor) => $contractor->id !== $placed->to_contractor_id);
            $this->open($outsourced->take(1)->map->fresh(), $this->clab, $taker, 'outsource', today()->subDays(3), 'Outsourced worker needed for the concreting works.');
        }

        // Past the 13-year limit: back to CLAB only
        if ($over = $aged->first(fn (Worker $worker) => $worker->workLimitTone() === 'over')) {
            $this->open(new Collection([$over]), $over->contractor, $this->clab, 'normal', today()->subDays(2), 'Past the 13-year limit in Malaysia; returned to CLAB.');
        }
    }

    /**
     * Two Normal workers past the 13-year limit and four reaching it within the year, picked by position from active
     * Normal workers in no open transfer. Once made, the same workers are returned.
     *
     * @return Collection<int, Worker>
     */
    private function ageWorkers(): Collection
    {
        $aged = Worker::whereDate('entered_at', '<=', today()->subYears(Worker::MAX_YEARS_IN_MALAYSIA - 1))->orderBy('entered_at')->get();
        if ($aged->isNotEmpty()) {
            return $aged;
        }

        $workers = Worker::where('type', 'normal')->where('status', 'active')->whereNotNull('entered_at')
            ->where('contractor_id', '!=', $this->clab->id)->whereNotIn('id', LocalTransfer::workerIdsInOpenTransfers())
            ->orderBy('id')->get();

        foreach (self::AGED as $position => $months) {
            if ($worker = $workers->get($position % max($workers->count(), 1))) {
                $entered = today()->subYears(Worker::MAX_YEARS_IN_MALAYSIA)->addMonths($months)->subDays(10);
                // Still 19 or older when they came
                $worker->update(['entered_at' => $entered, 'date_of_birth' => $worker->date_of_birth?->min($entered->copy()->subYears(19))]);
                $aged->push($worker);
            }
        }

        return $aged;
    }

    /**
     * Active workers of $type with a valid permit, with an active contractor since well before the returns, in no open transfer.
     *
     * @return Collection<int, Worker>
     */
    private function eligible(string $type): Collection
    {
        return Worker::where('type', $type)->where('status', 'active')
            ->whereIn('contractor_id', $this->activeContractors()->modelKeys())
            ->whereDate('permit_expires_at', '>', today()->addMonths(2))
            ->whereNotIn('id', LocalTransfer::workerIdsInOpenTransfers())
            ->whereHas('currentEmployment', fn ($q) => $q->whereDate('started_at', '<', today()->subMonths(8)))
            ->where(fn ($q) => $q->whereNull('entered_at')->orWhereDate('entered_at', '>', today()->subYears(11)))
            ->orderBy('id')->get();
    }

    /** @return Collection<int, Contractor> */
    private function activeContractors(): Collection
    {
        return Contractor::where('status', 'active')->orderBy('id')->get();
    }

    /** A transfer of $workers to $to, requested a week before $on and handed over on $on. */
    private function completed(Collection $workers, Contractor $to, string $type, Carbon $on, string $reason): LocalTransfer
    {
        $transfer = $this->transfer($workers, $workers->first()->contractor, $to, $type, $on->copy()->subWeek(), $reason, 'approved');
        $transfer->handOver($on, $this->requester->name);

        return $transfer;
    }

    /** A transfer of $workers from $from to $to, requested on $on and approved the next day, waiting for the handover. */
    private function open(Collection $workers, Contractor $from, Contractor $to, string $type, Carbon $on, string $reason): LocalTransfer
    {
        return $this->transfer($workers, $from, $to, $type, $on, $reason, 'approved');
    }

    private function transfer(Collection $workers, Contractor $from, Contractor $to, string $type, Carbon $submittedOn, string $reason, string $status): LocalTransfer
    {
        $transfer = LocalTransfer::create([
            'from_contractor_id' => $from->id,
            'to_contractor_id' => $to->id,
            'reference_no' => LocalTransfer::nextReferenceNo($submittedOn),
            'workers_count' => $workers->count(),
            'worker_type' => $type,
            'reason' => $reason,
            'status' => $status,
            'submitted_at' => $submittedOn,
        ]);
        $transfer->workers()->attach($workers->modelKeys());

        $requestedAt = $submittedOn->copy()->setTime(mt_rand(9, 12), mt_rand(0, 59));
        $request = ApprovalRequest::create([
            'subject_type' => $transfer->getMorphClass(),
            'subject_id' => $transfer->id,
            'flow_type' => $transfer->approvalFlowType(),
            'round' => 1,
            'requested_by' => $this->requester->id,
            'requested_by_name' => $this->requester->name,
            'requested_at' => $requestedAt,
            'status' => 'approved',
            'decided_by' => $this->management->id,
            'decided_by_name' => $this->management->name,
            'decided_at' => $requestedAt->copy()->addDay()->min(now()->subHour()),
        ]);

        // Each of its approval steps, approved: the CEO's last, those before it two hours after it was sent
        $steps = ApprovalFlow::ofType($request->flow_type)->steps;
        foreach ($steps as $i => $step) {
            $last = $i === $steps->count() - 1;
            $by = $last ? $this->management : $step->approver;
            $request->steps()->create([
                'subject_type' => $request->subject_type, 'subject_id' => $request->subject_id, 'round' => $request->round,
                'approval_flow_step_id' => $step->id, 'sort' => $i + 1, 'name' => $step->name,
                'reached_at' => $i === 0 ? $requestedAt : $requestedAt->copy()->addHours(2),
                'outcome' => 'approved', 'decided_by_id' => $by?->id, 'decided_by_name' => $by?->name, 'capacity' => 'approver',
                'decided_at' => $last ? $request->decided_at : $requestedAt->copy()->addHours(2),
            ]);
        }

        return $transfer->fresh();
    }
}
