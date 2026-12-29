<?php

namespace App\Support\Reports;

use App\Models\VdrBatchWorker;
use App\Models\Worker;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * VDR: each new worker handed over in the days chosen, with their first work permit and green card (what legacy called
 * First Year Renewal): submitted to and received from JIM, the green card processed and received, and its proforma
 * invoice; and how long JIM and the green card take.
 */
class FirstWorkPermits extends Report
{
    public const KEY = 'first-work-permits';

    public const CODE = 'VD03';

    public const MODULE = 'vdr';

    public const NAME = 'First work permits';

    public const DESCRIPTION = 'New workers after the handover: submitted to and received from JIM, and their green card with its proforma invoice.';

    /** Where a worker is, in order, as RESULT_SQL tells; the colours are VdrBatchWorker::standing()'s. */
    private const RESULTS = [
        'to_submit' => ['label' => 'To submit to JIM', 'color' => 'indigo'],
        'at_jim' => ['label' => 'Submitted to JIM', 'color' => 'purple'],
        'from_jim' => ['label' => 'Received from JIM', 'color' => 'cyan'],
        'processed' => ['label' => 'Green card processed', 'color' => 'sky'],
        'received' => ['label' => 'Green card received', 'color' => 'green'],
        'not_recorded' => ['label' => 'Green card not recorded', 'color' => 'zinc'],
        'none' => ['label' => 'None to come', 'color' => 'zinc'],
    ];

    /**
     * None will come for a worker said to get no PLKS or green card, nor for one whose record in Labour, which the PLKS goes
     * on, was deleted. A batch once ended with its last PLKS: nobody waits for the green cards of those completed then.
     */
    private const RESULT_SQL = "case when vdr_batch_workers.green_card_received_at is not null then 'received'
        when vdr_batch_workers.no_plks_at is not null or vdr_batch_workers.no_green_card_at is not null or vdr_batch_workers.worker_id is null then 'none'
        when exists (select 1 from vdr_batches where vdr_batches.id = vdr_batch_workers.vdr_batch_id and vdr_batches.status = 'completed') then 'not_recorded'
        when vdr_batch_workers.green_card_processed_at is not null then 'processed'
        when vdr_batch_workers.plks_printed_at is not null then 'from_jim'
        when vdr_batch_workers.jim_submitted_at is not null then 'at_jim' else 'to_submit' end";

    /** The chart's groups of RESULTS: what a worker still waits for. Those none will come for, or whose green card was not recorded, are left out. */
    private const GROUPS = [
        'plks' => ['label' => 'Waiting for PLKS', 'color' => 'amber', 'results' => ['to_submit', 'at_jim']],
        'green_card' => ['label' => 'Waiting for green card', 'color' => 'indigo', 'results' => ['from_jim', 'processed']],
        'received' => ['label' => 'Green card received', 'color' => 'teal', 'results' => ['received']],
    ];

    /** @var Collection<int, object>|null */
    private ?Collection $results = null;

    public function fields(): array
    {
        return [
            'period' => ['label' => 'Handed over', 'type' => 'range',
                'default' => ['start' => today()->startOfYear()->toDateString(), 'end' => today()->toDateString()]],
            'type' => ['label' => 'Worker type', 'type' => 'select', 'options' => ['all' => 'Normal and Outsource'] + Worker::TYPES, 'default' => 'all'],
            'result' => ['label' => 'Status', 'type' => 'select', 'options' => ['all' => 'Any'] + array_map(fn (array $result) => $result['label'], self::RESULTS), 'default' => 'all'],
        ];
    }

    public function columns(): array
    {
        return [
            ['label' => 'Worker'],
            ['label' => 'Passport no.'],
            ['label' => 'Contractor'],
            ['label' => 'Batch'],
            ['label' => 'Handed over'],
            ['label' => 'Submitted to JIM'],
            ['label' => 'Received from JIM'],
            ['label' => 'Green card processed'],
            ['label' => 'Green card received'],
            ['label' => 'Proforma invoice'],
            ['label' => 'Status'],
            ['label' => 'Note'],
        ];
    }

    /** The latest handover first. */
    public function query(): Builder
    {
        return $this->workers()
            ->select('vdr_batch_workers.*')
            ->selectRaw(self::RESULT_SQL.' as result')
            ->with('batch.workorder.contractor')
            ->orderByDesc('vdr_batch_workers.handed_over_at')
            ->orderBy('vdr_batch_workers.name')
            ->orderBy('vdr_batch_workers.id');
    }

    public function cells(object $row): array
    {
        $result = self::RESULTS[$row->result];

        return [
            $row->name,
            $row->passport_no,
            $row->batch->workorder->contractor?->name,
            ['text' => (string) $row->batch->batch_no, 'href' => route('vdr.batches.show', $row->batch)],
            ['date' => $row->handed_over_at],
            ['date' => $row->jim_submitted_at],
            ['date' => $row->plks_printed_at],
            ['date' => $row->green_card_processed_at],
            ['date' => $row->green_card_received_at],
            $row->proforma_invoice,
            ['text' => match (true) {
                $row->result !== 'none' => $result['label'],
                $row->no_green_card_at !== null => 'No green card',
                default => 'No PLKS',
            }, 'color' => $result['color']],
            match (true) {
                $row->result === 'none' => $row->no_plks_reason ?? $row->no_green_card_reason ?? 'Their record in Labour was deleted.',
                $row->result === 'not_recorded' => 'Before SKIM kept it.',
                default => null,
            },
        ];
    }

    public function shownFor(): array
    {
        return [
            ($this->filters['type'] === 'all' ? 'New workers' : 'New '.Worker::TYPES[$this->filters['type']].' workers').' handed over '.($this->daysInWords('period') ?? 'at any time'),
            $this->filters['result'] === 'all' ? 'any status' : 'status: '.self::RESULTS[$this->filters['result']]['label'],
            'as of '.today()->format('d M Y'),
        ];
    }

    /** How many got as far as each date, and how long JIM and the green card took those who have them. */
    public function summary(): array
    {
        $results = $this->results();
        $days = fn (string $column): string => ($average = $results->whereNotNull($column)->avg($column)) === null ? '—' : number_format($average, 1).' days';

        return [
            ['label' => 'Handed over', 'value' => $results->count()],
            ['label' => 'Submitted to JIM', 'value' => $results->whereNotNull('jim_submitted_at')->count()],
            ['label' => 'Received from JIM', 'value' => $results->whereNotNull('plks_printed_at')->count()],
            ['label' => 'Green card received', 'value' => $results->whereNotNull('green_card_received_at')->count()],
            ['label' => 'At JIM, on average', 'value' => $days('jim_days')],
            ['label' => 'JIM to green card, on average', 'value' => $days('green_card_days')],
        ];
    }

    /** By the month of the handover: where the workers are, stacked, and how many days JIM and the green card took on average. */
    public function charts(): array
    {
        $months = $this->byMonth($this->results(), 'handed_over_at', 'period');
        $average = fn (Collection $workers, string $column): ?float => ($days = $workers->whereNotNull($column))->isEmpty() ? null : round($days->avg($column), 1);

        return [
            [
                'key' => 'results',
                'title' => 'Workers handed over each month',
                'description' => 'What they still wait for now, by the month of the handover. Those with no PLKS or green card to come, or whose green card was not recorded, are left out.',
                'layout' => 'stack',
                'index' => 'month',
                'series' => array_map(fn (array $group) => ['label' => $group['label'], 'color' => $group['color']], self::GROUPS),
                'rows' => $months->map(fn (Collection $workers, string $month) => ['month' => $month] + array_map(fn (array $group) => $workers->whereIn('result', $group['results'])->count(), self::GROUPS))->values()->all(),
            ],
            [
                'key' => 'days',
                'title' => 'Days at JIM, and from JIM to the green card',
                'description' => 'On average, for those received so far, by the month of the handover.',
                'layout' => 'line',
                'index' => 'month',
                'series' => ['jim' => ['label' => 'At JIM', 'color' => 'indigo'], 'green_card' => ['label' => 'JIM to green card', 'color' => 'teal']],
                'rows' => $months->filter(fn (Collection $workers) => $average($workers, 'jim_days') !== null)
                    ->map(fn (Collection $workers, string $month) => ['month' => $month, 'jim' => $average($workers, 'jim_days'), 'green_card' => $average($workers, 'green_card_days')])->values()->all(),
            ],
        ];
    }

    /**
     * Each worker's dates, with what the figures and charts need, loaded once.
     *
     * @return Collection<int, object>
     */
    private function results(): Collection
    {
        return $this->results ??= $this->workers()->toBase()
            ->select('vdr_batch_workers.handed_over_at', 'vdr_batch_workers.jim_submitted_at', 'vdr_batch_workers.plks_printed_at', 'vdr_batch_workers.green_card_received_at')
            ->selectRaw(self::RESULT_SQL.' as result')->get()
            ->each(function (object $worker): void {
                $worker->jim_days = $worker->jim_submitted_at && $worker->plks_printed_at ? self::daysBetween($worker->jim_submitted_at, $worker->plks_printed_at) : null;
                $worker->green_card_days = $worker->plks_printed_at && $worker->green_card_received_at ? self::daysBetween($worker->plks_printed_at, $worker->green_card_received_at) : null;
            });
    }

    /** New workers handed over in the days chosen. */
    private function workers(): Builder
    {
        [$from, $to] = $this->days('period');

        return VdrBatchWorker::query()
            ->whereNotNull('vdr_batch_workers.handed_over_at')
            ->when($from, fn (Builder $query) => $query->where('vdr_batch_workers.handed_over_at', '>=', $from))
            ->when($to, fn (Builder $query) => $query->where('vdr_batch_workers.handed_over_at', '<=', $to))
            ->when($this->filters['type'] !== 'all', fn (Builder $query) => $query->whereHas('batch.workorder', fn (Builder $workorder) => $workorder->where('worker_type', $this->filters['type'])))
            ->when($this->filters['result'] !== 'all', fn (Builder $query) => $query->whereRaw('('.self::RESULT_SQL.') = ?', [$this->filters['result']]));
    }
}
