<?php

namespace App\Support\Reports;

use App\Models\OutsourceRenewalWorker;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Outsource renewal (CLAB's "Extension"): each worker whose renewal ended in the days chosen, renewed or not, not
 * submitted, or unfit and sent home, with how long it took from when the renewal was opened. Listed with VDR's reports,
 * as CLAB asked in its VDR module proposal (the user, 29 Dec 2026); PlksRenewals has the Normal workers' renewals.
 */
class OutsourceRenewals extends Report
{
    public const KEY = 'outsource-renewals';

    public const CODE = 'VD04';

    public const MODULE = 'vdr';

    public const NAME = 'Outsource renewal results';

    public const DESCRIPTION = 'Outsource workers whose renewal has a result: renewed or not, and how long it took.';

    /** Immigration's result, or the day the renewal ended for one who never got that far. */
    private const RESULT_ON = 'coalesce(outsource_renewal_workers.epass_received_at, outsource_renewal_workers.completed_at)';

    /** @var Collection<int, object>|null */
    private ?Collection $results = null;

    public function fields(): array
    {
        return [
            'period' => ['label' => 'Result', 'type' => 'range',
                'default' => ['start' => today()->startOfYear()->toDateString(), 'end' => today()->toDateString()]],
            'outcome' => ['label' => 'Outcome', 'type' => 'select', 'options' => ['all' => 'Any'] + array_map(fn (array $outcome) => $outcome['label'], OutsourceRenewalWorker::OUTCOMES), 'default' => 'all'],
        ];
    }

    public function columns(): array
    {
        return [
            ['label' => 'Worker'],
            ['label' => 'Passport no.'],
            ['label' => 'Contractor'],
            ['label' => 'Workorder'],
            ['label' => 'Opened'],
            ['label' => 'FOMEMA'],
            ['label' => 'To FWCMS/JIM'],
            ['label' => 'Result on'],
            ['label' => 'Days', 'align' => 'end'],
            ['label' => 'New permit expiry'],
            ['label' => 'Outcome'],
            ['label' => 'Note'],
        ];
    }

    /** The latest result first. */
    public function query(): Builder
    {
        return $this->workers()
            ->select('outsource_renewal_workers.*')
            ->with('renewal', 'contractor')
            ->orderByRaw(self::RESULT_ON.' desc')
            ->orderByDesc('outsource_renewal_workers.id');
    }

    /** The contractor is the one they were placed with when it was opened. The workorder links to the renewal for those who open that module. */
    public function cells(object $row): array
    {
        $on = $row->epass_received_at ?? $row->completed_at;

        return [
            $row->name,
            $row->new_passport_no ?? $row->passport_no,
            $row->contractor?->isClab() ? 'CLAB' : $row->contractor?->name,
            ['text' => $row->renewal->workorder_no] + (auth()->user()?->canOpen('renewal') ? ['href' => route('outsource-renewals.show', $row->renewal)] : []),
            ['date' => $row->renewal->submitted_at],
            $row->fomemaLabel(),
            ['date' => $row->fwcms_submitted_at],
            ['date' => $on],
            (int) $row->renewal->submitted_at->diffInDays($on),
            ['date' => $row->outcome === 'renewed' ? $row->new_permit_expires_at : null], // until then, the date planned
            ['text' => $row->outcomeLabel(), 'color' => $row->outcomeColor()],
            $row->outcome_note,
        ];
    }

    public function shownFor(): array
    {
        return [
            'Outsource workers whose renewal ended '.($this->daysInWords('period') ?? 'at any time'),
            $this->filters['outcome'] === 'all' ? 'any outcome' : OutsourceRenewalWorker::OUTCOMES[$this->filters['outcome']]['label'],
        ];
    }

    public function summary(): array
    {
        $results = $this->results();
        $renewed = $results->where('outcome', 'renewed');

        return [
            ['label' => 'Workers', 'value' => $results->count()],
            ['label' => 'Renewed', 'value' => $renewed->count().($results->isEmpty() ? '' : ' ('.round($renewed->count() / $results->count() * 100).'%)')],
            ['label' => 'Not renewed', 'value' => $results->where('outcome', 'not_renewed')->count(), 'tone' => 'expired'],
            ['label' => 'Not submitted', 'value' => $results->where('outcome', 'not_submitted')->count()],
            ['label' => 'Sent home (COM)', 'value' => $results->where('outcome', 'com')->count()],
            ['label' => 'Opened to renewed, on average', 'value' => $renewed->isEmpty() ? '—' : number_format($renewed->avg('days'), 1).' days'],
        ];
    }

    /** Each month of the days chosen: those renewed, not renewed or not submitted, and sent home, stacked; and how long the renewed took. */
    public function charts(): array
    {
        $months = $this->byMonth($this->results(), 'result_on', 'period');

        return [
            [
                'key' => 'results',
                'title' => 'Outsource renewals ended each month',
                'description' => 'Renewed, not renewed (or not submitted), and sent home, by the month of the result.',
                'layout' => 'stack',
                'index' => 'month',
                'series' => ['renewed' => ['label' => 'Renewed', 'color' => 'teal'], 'not_renewed' => ['label' => 'Not renewed or submitted', 'color' => 'amber'], 'com' => ['label' => 'Sent home (COM)', 'color' => 'indigo']],
                'rows' => $months->map(fn (Collection $workers, string $month) => [
                    'month' => $month, 'renewed' => $workers->where('outcome', 'renewed')->count(),
                    'not_renewed' => $workers->whereIn('outcome', ['not_renewed', 'not_submitted'])->count(), 'com' => $workers->where('outcome', 'com')->count(),
                ])->values()->all(),
            ],
            [
                'key' => 'days',
                'title' => 'Days to be renewed',
                'description' => "On average, from when the renewal was opened to Immigration's result, by the month of the result.",
                'layout' => 'line',
                'index' => 'month',
                'series' => ['days' => ['label' => 'Days, on average', 'color' => 'indigo']],
                'rows' => $months->map(fn (Collection $workers) => $workers->where('outcome', 'renewed'))->filter->isNotEmpty()
                    ->map(fn (Collection $renewed, string $month) => ['month' => $month, 'days' => round($renewed->avg('days'), 1)])->values()->all(),
            ],
        ];
    }

    /**
     * Each result, with what the figures and charts need, loaded once.
     *
     * @return Collection<int, object>
     */
    private function results(): Collection
    {
        return $this->results ??= $this->workers()
            ->join('outsource_renewals', 'outsource_renewals.id', '=', 'outsource_renewal_workers.outsource_renewal_id')
            ->toBase()->selectRaw('outsource_renewal_workers.outcome, outsource_renewals.submitted_at as opened_on, '.self::RESULT_ON.' as result_on')->get()
            ->each(function (object $worker): void {
                $worker->days = self::daysBetween($worker->opened_on, $worker->result_on);
            });
    }

    /** Workers whose renewal ended in the days chosen. */
    private function workers(): Builder
    {
        [$from, $to] = $this->days('period');

        return OutsourceRenewalWorker::query()
            ->whereNotNull('outsource_renewal_workers.outcome')
            ->whereRaw(self::RESULT_ON.' is not null')
            ->when($from, fn (Builder $query) => $query->whereRaw(self::RESULT_ON.' >= ?', [$from]))
            ->when($to, fn (Builder $query) => $query->whereRaw(self::RESULT_ON.' <= ?', [$to]))
            ->when($this->filters['outcome'] !== 'all', fn (Builder $query) => $query->where('outsource_renewal_workers.outcome', $this->filters['outcome']));
    }
}
