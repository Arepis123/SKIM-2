<?php

namespace App\Support;

use App\Models\Contractor;
use App\Models\LocalTransfer;
use App\Models\LocalTransferWorker;
use App\Models\OutsourceRenewal;
use App\Models\OutsourceRenewalWorker;
use App\Models\User;
use App\Models\VdrBatch;
use App\Models\VdrBatchWorker;
use App\Models\Worker;
use App\Models\WorkerContract;
use App\Models\WorkerEmployment;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Every outsource worker with a contractor, or about to go to one, and CLAB's contract placing them there
 * (OutsourceContract): Labour > Outsource Contracts. A worker is listed once for each of the KINDS they are:
 *  - placed: active with a contractor, whichever way they came. A contract is one on record (WorkerContract), as e-Salary
 *    reads them: a contract expiry keyed in on the worker is not one.
 *  - renewed: placed, and an outsource renewal renewed their permit since: their new contract is to be made.
 *  - vdr: arrived under a VDR batch, still to be handed over.
 *  - transfer: in an approved local transfer to a contractor, still to be handed over.
 * Where the contract is made decides what else it does, so make() makes each as its own page would: on the batch, the
 * transfer or the renewal, or directly for one only placed.
 *
 * @phpstan-type Row object{kind: string, source_id: int, parent_id: int, worker_id: ?int, name: string, passport_no: string, contractor_id: int, contractor: string, contract_id: ?int, reference: ?string, status: string, since: ?string, starts_at: ?string, ends_at: ?string}
 */
class PlacementContracts
{
    /** Where a worker stands, in the page's order: its tabs. */
    public const STATUSES = [
        'none' => 'No Contract',
        'renewed' => 'Pending',
        'ended' => 'Ended',
        'planned' => 'To Hand Over',
        'running' => 'On Contract',
    ];

    /** Those a contract is made for. */
    public const TO_MAKE = ['none', 'renewed', 'ended'];

    /** Each kind's module (User::MODULES): making its contract changes a record of that module. */
    public const KINDS = ['placed' => 'labour', 'renewed' => 'renewal', 'vdr' => 'vdr', 'transfer' => 'local-transfer'];

    /** The latest day a contract may start, in days from today. */
    public const STARTS_WITHIN_DAYS = 90;

    /** Every row, of all kinds, as a query to filter, sort and page. */
    public static function rows(): QueryBuilder
    {
        return DB::query()->fromSub(self::placed()->unionAll(self::arrived())->unionAll(self::transferring()), 'placements');
    }

    /** @return array<string, int> how many stand at each of the STATUSES */
    public static function counts(): array
    {
        return array_replace(array_fill_keys(array_keys(self::STATUSES), 0),
            self::rows()->selectRaw('status, count(*) as workers')->groupBy('status')->pluck('workers', 'status')->map(fn (int|string $value): int => (int) $value)->all());
    }

    /** What a row is ticked by: "vdr-12". */
    public static function key(object $row): string
    {
        return "{$row->kind}-{$row->source_id}";
    }

    /**
     * The rows of $keys whose contract is still to make.
     *
     * @param  list<string>  $keys
     * @return Collection<int, Row>
     */
    public static function toMake(array $keys): Collection
    {
        $ids = collect($keys)->map(fn (string $key): array => explode('-', $key, 2) + [1 => ''])
            ->filter(fn (array $key): bool => isset(self::KINDS[$key[0]]) && ctype_digit($key[1]))
            ->groupBy(0)->map(fn (Collection $keys): array => $keys->pluck(1)->map(fn (int|string $value): int => (int) $value)->all());

        return $ids->isEmpty() ? collect() : self::rows()->whereIn('status', self::TO_MAKE)
            ->where(fn (QueryBuilder $q) => $ids->each(fn (array $ids, string $kind) => $q->orWhere(fn (QueryBuilder $q) => $q->where('kind', $kind)->whereIn('source_id', $ids))))
            ->orderBy('contractor')->orderBy('name')->get();
    }

    /** Active outsource workers with a contractor, each with the contract they are on there, if any. */
    private static function placed(): QueryBuilder
    {
        $contracts = WorkerContract::stillPlaced()->selectRaw('worker_contracts.worker_id, max(worker_contracts.id) as contract_id')->groupBy('worker_contracts.worker_id');
        $renewed = OutsourceRenewal::contractsToMake()->selectRaw('outsource_renewal_workers.worker_id, max(outsource_renewal_workers.id) as line_id')->groupBy('outsource_renewal_workers.worker_id');
        $since = WorkerEmployment::selectRaw('max(worker_employments.started_at)')->whereColumn('worker_employments.worker_id', 'workers.id')->whereNull('worker_employments.ended_at');

        return Worker::query()
            ->join('contractors', 'contractors.id', '=', 'workers.contractor_id')
            ->leftJoinSub($contracts, 'placing', 'placing.worker_id', '=', 'workers.id')
            ->leftJoin('worker_contracts', 'worker_contracts.id', '=', 'placing.contract_id')
            ->leftJoinSub($renewed, 'renewed', 'renewed.worker_id', '=', 'workers.id')
            ->leftJoin('outsource_renewal_workers', 'outsource_renewal_workers.id', '=', 'renewed.line_id')
            // The renewal to make it for, or what made the one they are on
            ->leftJoin('outsource_renewals', 'outsource_renewals.id', '=', DB::raw('coalesce(outsource_renewal_workers.outsource_renewal_id, worker_contracts.outsource_renewal_id)'))
            ->leftJoin('local_transfers', 'local_transfers.id', '=', 'worker_contracts.local_transfer_id')
            ->leftJoin('vdr_batches', 'vdr_batches.id', '=', 'worker_contracts.vdr_batch_id')
            ->where('workers.type', 'outsource')->where('workers.status', 'active')
            ->where('contractors.clab_id', '!=', Contractor::CLAB_ID)
            ->selectRaw("case when renewed.line_id is null then 'placed' else 'renewed' end as kind, coalesce(renewed.line_id, workers.id) as source_id, workers.id as parent_id")
            ->selectRaw('workers.id as worker_id, workers.name, workers.passport_no, contractors.id as contractor_id, contractors.name as contractor, worker_contracts.id as contract_id')
            ->selectRaw('coalesce(outsource_renewals.workorder_no, local_transfers.reference_no, cast(vdr_batches.batch_no as char)) as reference')
            ->selectRaw("case when renewed.line_id is not null then 'renewed' when worker_contracts.id is null then 'none' when date(worker_contracts.ends_at) < ? then 'ended' else 'running' end as status", [today()->toDateString()])
            ->selectSub($since, 'since')
            ->selectRaw('worker_contracts.starts_at, worker_contracts.ends_at')
            ->toBase();
    }

    /** Workers of outsource VDR batches who arrived and wait for their handover. */
    private static function arrived(): QueryBuilder
    {
        return VdrBatchWorker::query()->atStage('arrived')
            ->join('vdr_batches', fn (JoinClause $join) => $join->on('vdr_batches.id', '=', 'vdr_batch_workers.vdr_batch_id')->whereIn('vdr_batches.status', VdrBatchWorker::STAGES))
            ->join('vdr_workorders', fn (JoinClause $join) => $join->on('vdr_workorders.id', '=', 'vdr_batches.vdr_workorder_id')->where('vdr_workorders.worker_type', 'outsource'))
            ->join('contractors', 'contractors.id', '=', 'vdr_workorders.contractor_id')
            ->selectRaw("'vdr' as kind, vdr_batch_workers.id as source_id, vdr_batches.id as parent_id")
            ->selectRaw('null as worker_id, vdr_batch_workers.name, vdr_batch_workers.passport_no, contractors.id as contractor_id, contractors.name as contractor, null as contract_id, cast(vdr_batches.batch_no as char) as reference')
            ->selectRaw("case when vdr_batch_workers.contract_generated_at is null then 'none' else 'planned' end as status")
            ->selectRaw('vdr_batch_workers.entry_date as since, vdr_batch_workers.contract_starts_at as starts_at, null as ends_at')
            ->toBase();
    }

    /** Workers of approved outsource local transfers to a contractor, who wait for their handover. */
    private static function transferring(): QueryBuilder
    {
        return LocalTransferWorker::query()
            ->join('local_transfers', fn (JoinClause $join) => $join->on('local_transfers.id', '=', 'local_transfer_worker.local_transfer_id')
                ->where('local_transfers.status', 'approved')->where('local_transfers.worker_type', 'outsource'))
            ->join('contractors', 'contractors.id', '=', 'local_transfers.to_contractor_id')
            ->join('workers', 'workers.id', '=', 'local_transfer_worker.worker_id')
            ->where('contractors.clab_id', '!=', Contractor::CLAB_ID)
            ->selectRaw("'transfer' as kind, local_transfer_worker.id as source_id, local_transfers.id as parent_id")
            ->selectRaw('workers.id as worker_id, workers.name, workers.passport_no, contractors.id as contractor_id, contractors.name as contractor, null as contract_id, local_transfers.reference_no as reference')
            ->selectRaw("case when local_transfers.contract_generated_at is null then 'none' else 'planned' end as status")
            ->selectRaw('local_transfers.submitted_at as since, local_transfers.contract_starts_at as starts_at, local_transfers.contract_ends_at as ends_at')
            ->toBase();
    }

    /**
     * $rows with the records behind them, for the page and the rules: "worker" (Labour's), "contract" (WorkerContract),
     * "batchWorker", "transfer" and "line" (a renewal's), each null unless the row's kind has one.
     *
     * @param  Collection<int, Row>  $rows
     * @return Collection<int, Row>
     */
    public static function withRecords(Collection $rows): Collection
    {
        $ids = fn (string $kind, string $column): array => $rows->where('kind', $kind)->pluck($column)->unique()->all();
        $workers = Worker::findMany($rows->pluck('worker_id')->filter()->unique())->keyBy('id');
        $contracts = WorkerContract::with('localTransfer', 'batch', 'outsourceRenewal')->findMany($rows->pluck('contract_id')->filter()->unique())->keyBy('id');
        $batchWorkers = VdrBatchWorker::with('batch')->findMany($ids('vdr', 'source_id'))->keyBy('id');
        $transfers = LocalTransfer::with('approvalRequest', 'workers')->findMany($ids('transfer', 'parent_id'))->keyBy('id');
        $lines = OutsourceRenewalWorker::with('renewal')->findMany($ids('renewed', 'source_id'))->keyBy('id');

        return $rows->each(function (object $row) use ($workers, $contracts, $batchWorkers, $transfers, $lines): void {
            $row->worker = $workers->get($row->worker_id);
            $row->contract = $contracts->get($row->contract_id);
            $row->batchWorker = $row->kind === 'vdr' ? $batchWorkers->get($row->source_id) : null;
            $row->transfer = $row->kind === 'transfer' ? $transfers->get($row->parent_id) : null;
            $row->line = $row->kind === 'renewed' ? $lines->get($row->source_id) : null;
        });
    }

    /**
     * The first day a contract for $row may start: the day they arrived, their transfer was approved or their ePass came;
     * or, for one with the contractor already, the day they went there, or the day after their last contract there ended.
     * Needs withRecords().
     */
    public static function earliestStart(object $row): ?Carbon
    {
        $day = match ($row->kind) {
            'vdr' => $row->batchWorker?->entry_date,
            'transfer' => $row->transfer?->earliestHandoverDate(),
            'renewed' => $row->line?->epass_received_at,
            default => collect([$row->since ? Carbon::parse($row->since) : null, $row->contract?->ends_at->copy()->addDay()])->filter()->max(),
        };

        return $day ? Carbon::instance($day)->startOfDay() : null;
    }

    /**
     * Why a contract until $end can't be made for one of $rows, or null: they reach the 13-year limit before it, a hard
     * block as on a local transfer. Someone arriving by VDR has just entered. Needs withRecords().
     *
     * @param  Collection<int, Row>  $rows
     */
    public static function limitProblem(Collection $rows, Carbon $end): ?string
    {
        foreach ($rows as $row) {
            if ($problem = $row->worker?->workLimitProblem($end)) {
                return "{$row->name}: {$problem} ({$end->format('d M Y')}). Shorten the contract or leave them out.";
            }
        }

        return null;
    }

    /**
     * The renewed workers of $rows whose new permit ends before $end: a warning only, as the contract may run past it.
     * Needs withRecords().
     *
     * @param  Collection<int, Row>  $rows
     * @return Collection<int, Row>
     */
    public static function pastPermit(Collection $rows, Carbon $end): Collection
    {
        return $rows->filter(fn (object $row): bool => (bool) $row->line?->new_permit_expires_at?->lt($end))->values();
    }

    /**
     * The contracts $rows make, a paper each: one for a VDR batch or a local transfer, and otherwise one a contractor,
     * renewed workers apart from the rest.
     *
     * @param  Collection<int, Row>  $rows
     * @return Collection<string, Collection<int, Row>>
     */
    public static function papers(Collection $rows): Collection
    {
        return $rows->groupBy(fn (object $row): string => $row->kind.'-'.(in_array($row->kind, ['vdr', 'transfer'], true) ? $row->parent_id : $row->contractor_id));
    }

    /**
     * Make the contracts of $keys, from $startsOn for $months months, each as the page of its batch, transfer or renewal
     * would. Every one must still be to make, with a local transfer's workers all in it (it has one contract). Returns
     * the papers to print and have signed.
     *
     * @param  list<string>  $keys
     * @return list<array{contractor: string, workers: int, url: string}>
     */
    public static function make(User $by, Carbon $startsOn, int $months, array $keys): array
    {
        abort_if($months < 1 || $months > OutsourceContract::MAX_MONTHS, 400);

        return DB::transaction(function () use ($by, $startsOn, $months, $keys): array {
            // Two staff can't make the same worker's: the second waits here, then finds it made
            $picked = self::toMake($keys);
            Worker::whereKey($picked->pluck('worker_id')->filter())->lockForUpdate()->get(['id']);
            LocalTransfer::whereKey($picked->where('kind', 'transfer')->pluck('parent_id'))->lockForUpdate()->get(['id']);

            $rows = self::withRecords(self::toMake($keys));
            abort_if($rows->isEmpty() || $rows->count() !== count(array_unique($keys)), 400);
            abort_if(self::limitProblem($rows, OutsourceContract::end($startsOn, $months)) !== null, 400);
            abort_if($rows->contains(fn (object $row): bool => (bool) self::earliestStart($row)?->gt($startsOn)), 400);

            return self::papers($rows)->map(fn (Collection $rows): array => [
                'contractor' => $rows[0]->contractor,
                'workers' => $rows->count(),
                'url' => match ($rows[0]->kind) {
                    'vdr' => self::makeForBatch($by, $startsOn, $months, $rows),
                    'transfer' => self::makeForTransfer($by, $startsOn, $months, $rows),
                    'renewed' => route('outsource-renewals.contract', OutsourceRenewal::makeContracts($by, $startsOn, $months, $rows->pluck('source_id')->all())->sole()['contract_id']),
                    default => self::makeDirectly($by, $startsOn, $months, $rows),
                },
            ])->values()->all();
        });
    }

    /** @param  Collection<int, Row>  $rows  of one batch */
    private static function makeForBatch(User $by, Carbon $startsOn, int $months, Collection $rows): string
    {
        $batch = VdrBatch::findOrFail($rows[0]->parent_id);
        $batch->generateContract($by, $startsOn, $rows->pluck('source_id')->all(), $months);

        return route('vdr.batches.letter', [$batch, 'contract', 'part' => $batch->workers->find($rows[0]->source_id)->contractPart()]);
    }

    /** @param  Collection<int, Row>  $rows  of one transfer */
    private static function makeForTransfer(User $by, Carbon $startsOn, int $months, Collection $rows): string
    {
        $transfer = $rows[0]->transfer;
        abort_unless($transfer->canGenerateContract() && ! $transfer->hasContract() && $transfer->workers->count() === $rows->count(), 400);
        $transfer->generateContract($startsOn, $by->name, $months);

        return route('local-transfers.contract', $transfer);
    }

    /** @param  Collection<int, Row>  $rows  of one contractor, whose workers are there already with no contract, or past the end of their last */
    private static function makeDirectly(User $by, Carbon $startsOn, int $months, Collection $rows): string
    {
        $workers = $rows->pluck('worker');
        $workers->each(fn (Worker $worker) => $worker->update(['contract_expires_at' => OutsourceContract::end($startsOn, $months)]));
        $contracts = WorkerContract::startFor($workers, $rows[0]->contractor_id, $startsOn, $months, [], $by->name);

        return route('labour.contracts.print', $contracts[0]);
    }

    /**
     * Where $row's contract is printed, or null: none made yet, or its batch, transfer or renewal is in a module $user
     * can't open. Needs withRecords().
     */
    public static function printUrl(object $row, User $user): ?string
    {
        $contract = $row->contract;
        [$module, $url] = match (true) {
            $row->batchWorker?->hasContract() => ['vdr', fn () => route('vdr.batches.letter', [$row->parent_id, 'contract', 'part' => $row->batchWorker->contractPart()])],
            $row->transfer?->hasContract() => ['local-transfer', fn () => route('local-transfers.contract', $row->transfer)],
            $contract === null => [null, null],
            $contract->local_transfer_id !== null => ['local-transfer', fn () => route('local-transfers.contract', $contract->local_transfer_id)],
            $contract->vdr_batch_id !== null => ['vdr', fn () => route('vdr.batches.letter', [$contract->vdr_batch_id, 'contract', 'part' => "{$contract->starts_at->format('Ymd')}-{$contract->period_months}-final"])],
            $contract->outsource_renewal_id !== null => ['renewal', fn () => route('outsource-renewals.contract', $contract)],
            default => ['labour', fn () => route('labour.contracts.print', $contract)],
        };

        return $module !== null && $user->canOpen($module) ? $url() : null;
    }

    /**
     * The batch, transfer or renewal $row's contract is made in, or was: its name, and its page for those who open its
     * module. Null for a contract made directly, or none. Needs withRecords().
     *
     * @return array{label: string, url: ?string}|null
     */
    public static function source(object $row, User $user): ?array
    {
        $contract = $row->contract;
        $batch = $row->batchWorker?->batch ?? ($row->line ? null : $contract?->batch);
        $transfer = $row->transfer ?? ($row->line ? null : $contract?->localTransfer);
        $renewal = $row->line?->renewal ?? $contract?->outsourceRenewal;

        return match (true) {
            $batch !== null => ['label' => "VDR batch {$batch->batch_no}", 'url' => $user->canOpen('vdr') ? route('vdr.batches.show', $batch) : null],
            $transfer !== null => ['label' => "Local transfer {$transfer->reference_no}", 'url' => $user->canOpen('local-transfer') ? route('local-transfers.show', $transfer) : null],
            $renewal !== null => ['label' => "Renewal {$renewal->workorder_no}", 'url' => $user->canOpen('renewal') ? route('outsource-renewals.show', $renewal) : null],
            default => null,
        };
    }
}
