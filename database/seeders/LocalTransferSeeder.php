<?php

namespace Database\Seeders;

use App\Models\ApprovalRequest;
use App\Models\Contractor;
use App\Models\LocalTransfer;
use App\Models\User;
use App\Models\Worker;
use App\Models\WorkerEmployment;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * The workers in each sample transfer, and how it ended. Runs after LabourSeeder (workers and their
 * employment history are in place) and before NotificationSeeder (which sends the approval requests).
 * Safe to run again on its own.
 *
 * Handed over: the workers whose employment history shows the transfer. Where a transfer moved more
 * workers than that history holds, workers whose first employer was the receiving contractor are added,
 * and their history is split at the transfer date so it agrees. Still open or rejected: active workers of the
 * sending contractor with a valid permit, no worker in two open transfers. Two of the oldest requests
 * are cancelled.
 *
 * Outsource: a transfer handed over in the last 13 months with mostly outsourced workers is an outsource
 * transfer on a 1-year contract (its other workers are made outsource too, so the records agree). So that a
 * contract past its end shows, the latest transfer handed over 12 to 14 months ago with a worker still placed is
 * made outsource too, if none is overdue already. Every third open transfer moves outsourced workers, where the
 * sending contractor has any; the second approved one of those already has its contract. Each outsourced worker's
 * own contract row comes from WorkerContractSeeder. Transfers to and from CLAB are ClabReturnSeeder's, and left alone.
 */
class LocalTransferSeeder extends Seeder
{
    private const REASONS = [
        "The project at the sending contractor's site has ended.",
        "Workers needed at the receiving contractor's new site.",
        'The sending contractor is downsizing after the project handover.',
        'The receiving contractor is the main contractor on the same project.',
        'The subcontract package moved to the receiving contractor.',
        'The workers asked to move; both contractors agreed.',
    ];

    private const CANCEL_REASONS = [
        'The receiving contractor no longer needs the workers.',
        'Submitted with the wrong receiving contractor; a new transfer will be made.',
    ];

    /** @var array<int, string> Officers who hand over and cancel transfers. */
    private array $staff;

    /** @var array<int, int> Workers already in an open transfer. */
    private array $inOpenTransfer = [];

    /** @var array<string, int> Transfers seen so far at each stage, and approved outsource ones (key 'contract'). */
    private array $turns = [];

    public function run(): void
    {
        mt_srand(907);
        $clabId = Contractor::includingClab()->where('clab_id', Contractor::CLAB_ID)->value('id');
        $transfers = LocalTransfer::query()->when($clabId, fn ($q) => $q->where('from_contractor_id', '!=', $clabId)->where('to_contractor_id', '!=', $clabId));
        DB::table('local_transfer_worker')->whereIn('local_transfer_id', (clone $transfers)->select('id'))->delete();
        (clone $transfers)->update([
            'worker_type' => 'normal', 'contract_no' => null, 'contract_starts_at' => null, 'contract_ends_at' => null,
            'contract_generated_at' => null, 'contract_generated_by' => null,
        ]);

        $this->staff = User::whereIn('role', [User::ROLE_STAFF, User::ROLE_SUPER_ADMIN])->orderBy('id')->pluck('name')->all();
        $activeContractors = Contractor::where('status', 'active')->pluck('id')->all();
        $dropped = [];

        foreach ((clone $transfers)->orderBy('submitted_at')->orderBy('id')->get() as $transfer) {
            // An open transfer can only go to an active contractor.
            if ($transfer->isOpen() && ! in_array($transfer->to_contractor_id, $activeContractors, true)) {
                $choices = array_values(array_diff($activeContractors, [$transfer->from_contractor_id]));
                $transfer->to_contractor_id = $choices[array_rand($choices)];
            }

            if ($transfer->status === 'completed') {
                $workerIds = $this->completedWorkers($transfer);
                $type = $this->completedType($transfer, $workerIds);
            } else {
                [$type, $workerIds] = $this->sendingWorkers($transfer);
            }

            if (! $workerIds) {
                $dropped[] = $transfer->id;

                continue;
            }

            $transfer->workers()->attach($workerIds);
            $transfer->fill([
                'workers_count' => count($workerIds),
                'worker_type' => $type,
                'reason' => $transfer->reason ?? self::REASONS[array_rand(self::REASONS)],
                'completed_by' => $transfer->status === 'completed' ? ($transfer->completed_by ?? $this->officer()) : null,
            ])->save();

            if ($type === 'outsource') {
                $this->contract($transfer, $workerIds);
            }
        }

        $this->drop($dropped);
        $this->cancelSome();
        $this->overdueContract();
        $this->numberContracts();
    }

    /**
     * Workers the transfer moved: those whose history shows it, then (if it moved more) workers with the
     * receiving contractor since well before it, whose history is split at the transfer date.
     *
     * @return array<int, int>
     */
    private function completedWorkers(LocalTransfer $transfer): array
    {
        $linked = WorkerEmployment::where('local_transfer_id', $transfer->id)->pluck('worker_id')->all();
        $missing = $transfer->workers_count - count($linked);

        if ($missing <= 0) {
            return $linked;
        }

        // A worker's first employer, from well before the transfer to well after it: the worker is said to have
        // started with the sending contractor and come over in this transfer.
        $joined = WorkerEmployment::query()
            ->where('contractor_id', $transfer->to_contractor_id)
            ->whereNull('local_transfer_id')
            ->whereDate('started_at', '<', $transfer->submitted_at->copy()->subDays(30))
            ->where(fn ($q) => $q->whereNull('ended_at')->orWhereDate('ended_at', '>', $transfer->completed_at->copy()->addDays(30)))
            ->whereNotIn('worker_id', $linked)
            ->orderBy('id')->get()->shuffle()->take($missing);

        foreach ($joined as $employment) {
            WorkerEmployment::create([
                'worker_id' => $employment->worker_id,
                'contractor_id' => $transfer->from_contractor_id,
                'started_at' => $employment->started_at,
                'ended_at' => $transfer->completed_at,
            ]);
            $employment->update(['started_at' => $transfer->completed_at, 'local_transfer_id' => $transfer->id]);
        }

        return [...$linked, ...$joined->pluck('worker_id')->all()];
    }

    /**
     * Handed over in the last 13 months with at least half its workers outsourced: an outsource transfer, its
     * 1-year contract still running or just ended. Its other workers are made outsource too.
     *
     * @param  array<int, int>  $workerIds
     */
    private function completedType(LocalTransfer $transfer, array $workerIds): string
    {
        $types = Worker::whereKey($workerIds)->pluck('type');
        $outsourced = $types->filter(fn (string $type) => $type === 'outsource')->count();

        if (! $workerIds || $transfer->completed_at->lt(today()->subMonths(13)) || $outsourced * 2 < $types->count()) {
            return 'normal';
        }

        Worker::whereKey($workerIds)->update(['type' => 'outsource']);

        return 'outsource';
    }

    /**
     * Workers asked for: active workers of the sending contractor with a valid permit, all of one type. Every
     * third transfer at each stage moves outsourced workers, where there are any. A worker is in at most one
     * open transfer.
     *
     * @return array{0: string, 1: array<int, int>}
     */
    private function sendingWorkers(LocalTransfer $transfer): array
    {
        $eligible = Worker::where('contractor_id', $transfer->from_contractor_id)
            ->where('status', 'active')
            ->whereDate('permit_expires_at', '>', today())
            ->whereNotIn('id', $this->inOpenTransfer)
            ->orderBy('id')->get(['id', 'type']);

        $turn = $this->turns[$transfer->status] = ($this->turns[$transfer->status] ?? -1) + 1;
        $type = $turn % 3 === 0 ? 'outsource' : 'normal';
        if ($eligible->where('type', $type)->isEmpty()) {
            $type = $type === 'outsource' ? 'normal' : 'outsource';
        }

        $ids = $eligible->where('type', $type)->pluck('id')->shuffle()->take($transfer->workers_count)->all();

        if ($transfer->isOpen()) {
            $this->inOpenTransfer = [...$this->inOpenTransfer, ...$ids];
        }

        return [$type, $ids];
    }

    /**
     * The 1-year contract (numbered later, in date order). Handed over: generated that morning, running from the
     * handover, and the workers still placed have it as their contract expiry. Approved: every second one was
     * generated four days after the request, planned to start a week later; the others wait for staff.
     *
     * @param  array<int, int>  $workerIds
     */
    private function contract(LocalTransfer $transfer, array $workerIds): void
    {
        if ($transfer->status === 'completed') {
            $start = $transfer->completed_at->copy();
            $generatedAt = $start->copy()->setTime(9, mt_rand(0, 45));
        } elseif ($transfer->status === 'approved') {
            $turn = $this->turns['contract'] = ($this->turns['contract'] ?? -1) + 1;
            if ($turn % 2 === 0 || $transfer->submitted_at->gt(today()->subDays(5))) {
                return;
            }
            $generatedAt = $transfer->submitted_at->copy()->addDays(4)->setTime(mt_rand(10, 16), mt_rand(0, 59));
            $start = $generatedAt->copy()->addWeek()->startOfDay();
        } else {
            return;
        }

        $transfer->update([
            'contract_starts_at' => $start,
            'contract_ends_at' => LocalTransfer::contractEnd($start),
            'contract_generated_at' => $generatedAt,
            'contract_generated_by' => $this->officer(),
        ]);

        if ($transfer->status === 'completed') {
            Worker::whereKey($workerIds)->where('contractor_id', $transfer->to_contractor_id)->update(['contract_expires_at' => $transfer->contract_ends_at]);
        }
    }

    /** The latest transfer handed over 12 to 14 months ago with a worker still placed, unless a contract is overdue already. */
    private function overdueContract(): void
    {
        if (LocalTransfer::dueBackToClab()->whereDate('contract_ends_at', '<', today())->exists()) {
            return;
        }

        $transfer = LocalTransfer::where('status', 'completed')->where('worker_type', 'normal')
            ->whereBetween('completed_at', [today()->subMonths(14)->toDateString(), today()->subYear()->subDay()->toDateString()])
            ->whereHas('workers', fn ($q) => $q->whereColumn('workers.contractor_id', 'local_transfers.to_contractor_id')->where('workers.status', 'active'))
            ->orderByDesc('completed_at')->first();

        if ($transfer) {
            $workerIds = $transfer->workers()->pluck('workers.id')->all();
            Worker::whereKey($workerIds)->update(['type' => 'outsource']);
            $transfer->update(['worker_type' => 'outsource']);
            $this->contract($transfer, $workerIds);
        }
    }

    /** "OSC-2612-00001": contracts numbered by month, in the order they were generated. */
    private function numberContracts(): void
    {
        $numbers = [];

        foreach (LocalTransfer::whereNotNull('contract_generated_at')->orderBy('contract_generated_at')->orderBy('id')->get() as $transfer) {
            $month = $transfer->contract_generated_at->format('ym');
            $numbers[$month] = ($numbers[$month] ?? 0) + 1;
            $transfer->update(['contract_no' => sprintf('OSC-%s-%05d', $month, $numbers[$month])]);
        }
    }

    /** Transfers no worker could be found for, with their requests and the notifications they sent. */
    private function drop(array $ids): void
    {
        if (! $ids) {
            return;
        }

        $requestIds = ApprovalRequest::where('subject_type', 'local_transfer')->whereIn('subject_id', $ids)->pluck('id')->all();
        if ($requestIds) {
            DB::table('notifications')->whereIn('data->approval_request_id', $requestIds)->delete();
            ApprovalRequest::whereKey($requestIds)->delete();
        }

        LocalTransfer::whereKey($ids)->delete();
    }

    /** Two of the oldest requests were called off the day after they were made. */
    private function cancelSome(): void
    {
        $missing = 2 - LocalTransfer::where('status', 'cancelled')->count();

        if ($missing <= 0) {
            return;
        }

        foreach (LocalTransfer::where('status', 'requested')->orderBy('submitted_at')->orderBy('id')->limit($missing)->get() as $i => $transfer) {
            $transfer->update([
                'status' => 'cancelled',
                'cancelled_at' => $transfer->submitted_at->copy()->addDay()->setTime(mt_rand(9, 16), mt_rand(0, 59))->min(now()->subHour()),
                'cancelled_by' => $this->officer(),
                'cancel_reason' => self::CANCEL_REASONS[$i % count(self::CANCEL_REASONS)],
            ]);
            ApprovalRequest::where('subject_type', 'local_transfer')->where('subject_id', $transfer->id)->get()->each->withdraw();
        }
    }

    private function officer(): string
    {
        return $this->staff[array_rand($this->staff)];
    }
}
