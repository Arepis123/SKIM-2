<?php

namespace App\Support;

use App\Models\VdrBatch;
use App\Models\VdrBatchWorker;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * How far the VDR workers' papers are, for the VDR dashboard: their Calling Visa (CV), eVisa and work permit (PLKS),
 * each submitted on one date and printed on another (STEPS), counted in the database. A PLKS is submitted when the
 * worker is submitted to Immigration (JIM), and printed when it is received from them. Of the batches applied for in a
 * period (periods()).
 *
 * A worker submitted is "processed" once printed, or while still waiting. One whose application ended before the print
 * (rejected by FWCMS, closed, did not turn up, or left with no PLKS to come) is neither: nothing will be printed, so it
 * is not left to chase. Nor is the CV of a worker who comes on an eVisa: one who arrived without it, or an outsource
 * worker whose eVisa was submitted.
 */
final class VdrProgress
{
    /** The papers, each with its columns, and the batch statuses at which one submitted still waits for its print. */
    public const STEPS = [
        'cv' => ['name' => 'CV', 'submitted' => 'vdr_batches.fwcms_submitted_at', 'printed' => 'vdr_batch_workers.cv_printed_at', 'waits_at' => VdrBatchWorker::STAGES],
        'evisa' => ['name' => 'eVisa', 'submitted' => 'vdr_batch_workers.evisa_submitted_at', 'printed' => 'vdr_batch_workers.evisa_printed_at', 'waits_at' => VdrBatchWorker::STAGES],
        'plks' => ['name' => 'PLKS', 'submitted' => 'vdr_batch_workers.jim_submitted_at', 'printed' => 'vdr_batch_workers.plks_printed_at', 'waits_at' => ['jim_submitted', 'jim_received']],
    ];

    /** One who comes on an eVisa, with no CV to wait for: arrived without it, or outsourced with their eVisa submitted. */
    private const ON_EVISA = "(vdr_batch_workers.cv_printed_at is null and (vdr_batch_workers.entry_date is not null or (vdr_workorders.worker_type = 'outsource' and vdr_batch_workers.evisa_submitted_at is not null)))";

    /** Stages before FWCMS: the worker's CV is not processed yet. */
    private const NOT_PROCESSED_AT = ['draft', 'received', 'in_approval', 'approved'];

    /** How long one waiting has waited (Count Day), from this many days. */
    public const AGES = [
        'normal' => ['from' => 0, 'days' => '0 to 7 days', 'label' => 'Normal', 'color' => 'green'],
        'attention' => ['from' => 8, 'days' => '8 to 14 days', 'label' => 'Needs attention', 'color' => 'amber'],
        'urgent' => ['from' => 15, 'days' => '15 days or more', 'label' => 'Act now', 'color' => 'red'],
    ];

    /** Which workers the details list shows. */
    public const FILTERS = [
        'waiting' => 'Anything not printed',
        'cv_not_processed' => 'CV not processed',
        'cv_processed' => 'CV processed',
        'cv_printed' => 'CV printed',
        'cv_waiting' => 'CV not printed',
        'evisa_processed' => 'eVisa processed',
        'evisa_printed' => 'eVisa printed',
        'evisa_waiting' => 'eVisa not printed',
        'plks_processed' => 'Submitted to JIM',
        'plks_printed' => 'PLKS printed',
        'plks_waiting' => 'PLKS not printed',
    ];

    private const RECENT = 'recent';

    private ?CarbonInterface $from = null;

    private ?CarbonInterface $until = null;

    /** @param  string  $period  a periods() key: the last 12 months, a year, or "all" */
    public function __construct(string $period = self::RECENT)
    {
        if ($period === self::RECENT) {
            $this->from = today()->startOfMonth()->subMonths(11);
        } elseif (ctype_digit($period)) {
            $this->from = Carbon::create((int) $period);
            $this->until = Carbon::create((int) $period + 1);
        }
    }

    /** @return array<string, string> the periods to choose from: the last 12 months, each year batches were applied for in, all time */
    public static function periods(): array
    {
        $first = VdrBatch::min('submitted_at');
        $years = range(today()->year, $first ? min(today()->year, (int) substr($first, 0, 4)) : today()->year);

        return [self::RECENT => 'Last 12 months'] + array_combine($years, array_map(strval(...), $years)) + ['all' => 'All time'];
    }

    /**
     * The key figures: "total" is every worker but those whose application ended before they had a visa ("left_out").
     *
     * @return array{total: int, left_out: int, cv_not_processed: int, cv_processed: int, cv_printed: int, cv_waiting: int, evisa_processed: int, evisa_printed: int, evisa_waiting: int, plks_processed: int, plks_printed: int, plks_waiting: int}
     */
    public function figures(): array
    {
        $ended = "'".implode("', '", [...VdrBatch::ENDED_STAGES, 'approval_rejected'])."'";
        $query = $this->query()->toBase()->selectRaw('count(*) as everyone')
            ->selectRaw("sum(case when vdr_batch_workers.cv_printed_at is null and vdr_batch_workers.evisa_printed_at is null and vdr_batch_workers.entry_date is null
                and (vdr_batch_workers.is_ptm = 1 or vdr_batches.status in ({$ended})) then 1 else 0 end) as left_out");
        foreach (array_keys(self::FILTERS) as $filter) {
            $query->selectRaw('sum(case when '.self::sql($filter)." then 1 else 0 end) as {$filter}");
        }
        $counts = array_map(intval(...), (array) $query->first());

        return ['total' => $counts['everyone'] - $counts['left_out']] + $counts;
    }

    /** Workers waiting for any print whose batch was applied for outside the period: they would be missed otherwise. */
    public function waitingOutside(): int
    {
        return $this->from === null ? 0 : (new self('all'))->query()->whereRaw(self::sql('waiting'))
            ->where(fn (Builder $query) => $query->where('vdr_batches.submitted_at', '<', $this->from->toDateString())
                ->when($this->until, fn (Builder $query) => $query->orWhere('vdr_batches.submitted_at', '>=', $this->until->toDateString())))
            ->count();
    }

    /**
     * Each date $step was submitted on: how many workers, how many of them processed, printed and not printed, and the
     * days counted, to the last print once all are printed, or to today. Those still waiting come first, oldest on top.
     *
     * @return Collection<int, object{date: Carbon, submitted: int, processed: int, printed: int, waiting: int, days: int, age: ?string}>
     */
    public function byDate(string $step): Collection
    {
        $columns = self::STEPS[$step];
        $sum = fn (string $state) => 'sum(case when '.self::sql("{$step}_{$state}")." then 1 else 0 end) as {$state}";

        $rows = $this->query()->toBase()
            ->whereNotNull($columns['submitted'])
            ->when($step === 'cv', fn ($query) => $query->whereRaw('not '.self::ON_EVISA))
            ->selectRaw("{$columns['submitted']} as day, count(*) as submitted, {$sum('processed')}, {$sum('printed')}, {$sum('waiting')}, max({$columns['printed']}) as last_printed")
            ->groupBy($columns['submitted'])
            ->orderBy('day')
            ->get()
            ->map(function (object $row): object {
                $date = Carbon::parse($row->day);
                $waiting = (int) $row->waiting;
                $days = self::days($date, $waiting || ! $row->last_printed ? null : Carbon::parse($row->last_printed));

                return (object) [
                    'date' => $date, 'submitted' => (int) $row->submitted, 'processed' => (int) $row->processed, 'printed' => (int) $row->printed,
                    'waiting' => $waiting, 'days' => $days, 'age' => $waiting ? self::age($days) : null,
                ];
            });

        return $rows->where('waiting', '>', 0)->concat($rows->where('waiting', 0)->reverse())->values();
    }

    /**
     * The workers themselves, by workorder (the newest first) and batch; or, for those not printed, the longest waiting first.
     *
     * @param  string  $filter  a FILTERS key, or '' for every worker
     * @param  string  $on  only those submitted on this date, for a filter of one step
     */
    public function workers(string $filter = '', string $on = '', string $search = ''): Builder
    {
        $step = self::step($filter);
        $search = trim($search);

        return $this->query()
            ->join('contractors', 'contractors.id', '=', 'vdr_workorders.contractor_id')
            ->select('vdr_batch_workers.*')
            ->with(['batch.workorder.contractor', 'batch.approvalRequest.steps', 'labourWorker', 'recruiter'])
            ->when(isset(self::FILTERS[$filter]), fn (Builder $query) => $query->whereRaw(self::sql($filter)))
            ->when($step && $on !== '', fn (Builder $query) => $query->whereDate(self::STEPS[$step]['submitted'], $on))
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->whereAny(['vdr_batch_workers.name', 'vdr_batch_workers.passport_no', 'vdr_batch_workers.fwcms_ref', 'vdr_batch_workers.cv_receipt_no',
                    'vdr_workorders.workorder_no', 'contractors.name', 'contractors.clab_id'], 'like', "%{$search}%")
                ->when(ctype_digit($search), fn (Builder $query) => $query->orWhere('vdr_batches.batch_no', (int) $search))))
            ->when($step && str_ends_with($filter, '_waiting'), fn (Builder $query) => $query->orderBy(self::STEPS[$step]['submitted']))
            ->orderByDesc('vdr_workorders.submitted_at')->orderByDesc('vdr_workorders.id')
            ->orderByDesc('vdr_batches.batch_no')->orderBy('vdr_batch_workers.id');
    }

    /** The step a filter is about: "cv_waiting" is CV's. None for every worker, or those waiting for anything. */
    public static function step(string $filter): ?string
    {
        $step = strstr($filter, '_', true);

        return isset(self::FILTERS[$filter], self::STEPS[$step]) && $filter !== 'cv_not_processed' ? $step : null;
    }

    /** When $step was submitted for $worker (with their batch), if it was. */
    public static function submittedOn(VdrBatchWorker $worker, string $step): ?CarbonInterface
    {
        return match ($step) {
            'cv' => $worker->batch->fwcms_submitted_at,
            'evisa' => $worker->evisa_submitted_at,
            'plks' => $worker->jim_submitted_at,
        };
    }

    /**
     * $worker's Count Day for $step: from its submission to its print, or to today while it is waited for.
     *
     * @return array{days: int, age: ?string}|null the age (an AGES key) only while waiting; null when there is nothing to count
     */
    public static function countDay(VdrBatchWorker $worker, string $step): ?array
    {
        $submitted = self::submittedOn($worker, $step);
        $printed = $worker->{"{$step}_printed_at"};
        $waiting = ! $printed && ! $worker->is_ptm && ! $worker->no_plks_at && in_array($worker->batch->status, self::STEPS[$step]['waits_at'], true)
            && ! ($step === 'cv' && ($worker->entry_date || ($worker->evisa_submitted_at && $worker->batch->workorder->isOutsource())));
        if (! $submitted || (! $printed && ! $waiting)) {
            return null;
        }
        $days = self::days($submitted, $printed);

        return ['days' => $days, 'age' => $waiting ? self::age($days) : null];
    }

    /** @return string the AGES key of a wait of $days */
    public static function age(int $days): string
    {
        return collect(self::AGES)->filter(fn (array $age): bool => $days >= $age['from'])->keys()->last() ?? 'normal';
    }

    private static function days(CarbonInterface $from, ?CarbonInterface $to): int
    {
        return max(0, (int) $from->diffInDays($to ?? today()));
    }

    /** The workers of batches applied for in the period, with their batch and workorder joined. */
    private function query(): Builder
    {
        return VdrBatchWorker::query()
            ->join('vdr_batches', 'vdr_batches.id', '=', 'vdr_batch_workers.vdr_batch_id')
            ->join('vdr_workorders', 'vdr_workorders.id', '=', 'vdr_batches.vdr_workorder_id')
            ->when($this->from, fn (Builder $query) => $query->where('vdr_batches.submitted_at', '>=', $this->from->toDateString()))
            ->when($this->until, fn (Builder $query) => $query->where('vdr_batches.submitted_at', '<', $this->until->toDateString()));
    }

    /** What $filter (a FILTERS key) means, on the joined tables. Made of this class's own constants only. */
    private static function sql(string $filter): string
    {
        $in = fn (array $statuses): string => "vdr_batches.status in ('".implode("', '", $statuses)."')";

        if ($filter === 'waiting') {
            return '('.implode(' or ', array_map(fn (string $step) => self::sql("{$step}_waiting"), array_keys(self::STEPS))).')';
        }
        if ($filter === 'cv_not_processed') {
            return $in(self::NOT_PROCESSED_AT);
        }

        [$step, $state] = explode('_', $filter);
        ['submitted' => $submitted, 'printed' => $printed, 'waits_at' => $waitsAt] = self::STEPS[$step];
        $isPrinted = "({$submitted} is not null and {$printed} is not null)";
        $isWaiting = "({$submitted} is not null and {$printed} is null and vdr_batch_workers.is_ptm = 0 and vdr_batch_workers.no_plks_at is null and {$in($waitsAt)}".($step === 'cv' ? ' and not '.self::ON_EVISA : '').')';

        return match ($state) {
            'printed' => $isPrinted,
            'waiting' => $isWaiting,
            'processed' => "({$isPrinted} or {$isWaiting})",
        };
    }
}
