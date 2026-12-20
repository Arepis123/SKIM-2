<?php

namespace App\Support\Reports;

use App\Models\PermitRenewal;
use App\Models\PermitRenewalWorker;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Renewal: each worker JIM decided on in the days chosen, renewed or not, from the counter or e-CLAB, with how long it
 * took from the application to JIM's result. Not renewed workers keep the reason staff noted.
 */
class PlksRenewals extends Report
{
    public const KEY = 'plks-renewals';

    public const CODE = 'RN01';

    public const MODULE = 'renewal';

    public const NAME = 'PLKS renewal results';

    public const DESCRIPTION = 'Workers JIM decided on: renewed or not, and how long it took.';

    /** @var Collection<int, object>|null */
    private ?Collection $results = null;

    private const VIA = ['all' => 'Counter and e-CLAB', 'counter' => 'Counter', 'eclab' => 'e-CLAB'];

    public function fields(): array
    {
        return [
            'period' => ['label' => "JIM's result", 'type' => 'range',
                'default' => ['start' => today()->startOfYear()->toDateString(), 'end' => today()->toDateString()]],
            'type' => ['label' => 'Type', 'type' => 'select', 'options' => ['all' => 'Normal/PLKS and Special Pass'] + PermitRenewal::WORKORDER_TYPES, 'default' => 'all'],
            'via' => ['label' => 'From', 'type' => 'select', 'options' => self::VIA, 'default' => 'all'],
            'outcome' => ['label' => 'Result', 'type' => 'select', 'options' => ['all' => 'Renewed or not', 'renewed' => 'Renewed', 'not_renewed' => 'Not renewed'], 'default' => 'all'],
        ];
    }

    public function columns(): array
    {
        return [
            ['label' => 'Worker'],
            ['label' => 'Passport no.'],
            ['label' => 'Contractor'],
            ['label' => 'Workorder'],
            ['label' => 'Type'],
            ['label' => 'From'],
            ['label' => 'Applied'],
            ['label' => 'To JIM'],
            ['label' => "JIM's result"],
            ['label' => 'Days', 'align' => 'end'],
            ['label' => 'Result'],
            ['label' => 'Note'],
        ];
    }

    /** The latest result first. */
    public function query(): Builder
    {
        return $this->workers()
            ->with('renewal.contractor')
            ->orderByDesc('permit_renewal_workers.jim_received_at')
            ->orderByDesc('permit_renewal_workers.id');
    }

    public function cells(object $row): array
    {
        $outcome = PermitRenewalWorker::OUTCOMES[$row->outcome];

        return [
            $row->name,
            $row->new_passport_no ?? $row->passport_no,
            $row->renewal->contractor?->name,
            ['text' => $row->renewal->workorder_no, 'href' => route('renewals.show', $row->renewal)],
            $row->renewal->workorderTypeLabel(),
            $row->renewal->isFromEclab() ? 'e-CLAB' : 'Counter',
            ['date' => $row->renewal->submitted_at],
            ['date' => $row->jim_submitted_at],
            ['date' => $row->jim_received_at],
            (int) $row->renewal->submitted_at->diffInDays($row->jim_received_at),
            ['text' => $outcome['label'], 'color' => $outcome['color']],
            $row->outcome_note,
        ];
    }

    public function shownFor(): array
    {
        return [
            ($this->filters['outcome'] === 'all' ? 'Workers' : PermitRenewalWorker::OUTCOMES[$this->filters['outcome']]['label'].' workers')
                .", JIM's result ".($this->daysInWords('period') ?? 'at any time'),
            $this->filters['type'] === 'all' ? 'Normal/PLKS and Special Pass' : PermitRenewal::WORKORDER_TYPES[$this->filters['type']],
            'from '.str(self::VIA[$this->filters['via']])->replace('Counter', 'the counter'),
        ];
    }

    /** Renewed and not, and on average how many days from the application to JIM's result, and at JIM. */
    public function summary(): array
    {
        $workers = $this->results();

        $renewed = $workers->where('outcome', 'renewed')->count();
        $average = function (string $from) use ($workers): string {
            $taken = $workers->filter(fn (object $worker) => $worker->{$from} !== null)
                ->map(fn (object $worker) => (strtotime($worker->jim_received_at) - strtotime($worker->{$from})) / 86400);

            return $taken->isEmpty() ? '—' : number_format($taken->avg(), 1).' days';
        };

        return [
            ['label' => 'Workers', 'value' => $workers->count()],
            ['label' => 'Renewed', 'value' => $renewed.($workers->isEmpty() ? '' : ' ('.round($renewed / $workers->count() * 100).'%)')],
            ['label' => 'Not renewed', 'value' => $workers->count() - $renewed, 'tone' => 'expired'],
            ['label' => 'Applied to result, on average', 'value' => $average('applied_at')],
            ['label' => 'At JIM, on average', 'value' => $average('jim_submitted_at')],
        ];
    }

    /**
     * Each month of the days chosen: how many were renewed and not, stacked; and on average how many days from the
     * application to JIM's result (no point for a month without results).
     */
    public function charts(): array
    {
        $byMonth = $this->results()->groupBy(fn (object $worker) => substr($worker->jim_received_at, 0, 7));
        [$from, $to] = $this->days('period');
        $first = ($from ?? ($byMonth->keys()->min() ? CarbonImmutable::parse($byMonth->keys()->min().'-01') : today()))->startOfMonth();
        $last = ($to ?? today())->startOfMonth();

        $months = [];
        for ($month = $first->toImmutable(); $month->lte($last); $month = $month->addMonth()) {
            $results = $byMonth->get($month->format('Y-m'), collect());
            $months[] = [
                'month' => $month->toDateString(),
                'renewed' => $results->where('outcome', 'renewed')->count(),
                'not_renewed' => $results->where('outcome', 'not_renewed')->count(),
                'days' => $results->isEmpty() ? null : round($results->avg(fn (object $worker) => (strtotime($worker->jim_received_at) - strtotime($worker->applied_at)) / 86400), 1),
            ];
        }

        return [
            [
                'key' => 'results',
                'title' => "JIM's results each month",
                'description' => 'Workers renewed and not renewed, by the month of the result.',
                'layout' => 'stack',
                'index' => 'month',
                'series' => ['renewed' => ['label' => 'Renewed', 'color' => 'teal'], 'not_renewed' => ['label' => 'Not renewed', 'color' => 'amber']],
                'rows' => array_map(fn (array $month) => array_diff_key($month, ['days' => true]), $months),
            ],
            [
                'key' => 'days',
                'title' => "Days to JIM's result",
                'description' => "On average, from the application to JIM's result, by the month of the result.",
                'layout' => 'line',
                'index' => 'month',
                'series' => ['days' => ['label' => 'Days, on average', 'color' => 'indigo']],
                'rows' => array_values(array_map(fn (array $month) => ['month' => $month['month'], 'days' => $month['days']], array_filter($months, fn (array $month) => $month['days'] !== null))),
            ],
        ];
    }

    /**
     * Each result in the days chosen, with the dates the figures and charts need, loaded once.
     *
     * @return Collection<int, object>
     */
    private function results(): Collection
    {
        return $this->results ??= $this->workers()
            ->join('permit_renewals', 'permit_renewals.id', '=', 'permit_renewal_workers.permit_renewal_id')
            ->toBase()
            ->get(['permit_renewal_workers.outcome', 'permit_renewal_workers.jim_submitted_at', 'permit_renewal_workers.jim_received_at', 'permit_renewals.submitted_at as applied_at']);
    }

    /** Workers with JIM's result, renewed or not, in the days chosen. */
    private function workers(): Builder
    {
        [$from, $to] = $this->days('period');

        return PermitRenewalWorker::query()
            ->whereIn('permit_renewal_workers.outcome', $this->filters['outcome'] === 'all' ? ['renewed', 'not_renewed'] : [$this->filters['outcome']])
            ->whereNotNull('permit_renewal_workers.jim_received_at')
            ->when($from, fn (Builder $query) => $query->where('permit_renewal_workers.jim_received_at', '>=', $from))
            ->when($to, fn (Builder $query) => $query->where('permit_renewal_workers.jim_received_at', '<=', $to))
            ->when($this->filters['type'] !== 'all' || $this->filters['via'] !== 'all', fn (Builder $query) => $query->whereHas('renewal', fn (Builder $renewal) => $renewal
                ->when($this->filters['type'] !== 'all', fn (Builder $q) => $q->where('workorder_type', $this->filters['type']))
                ->when($this->filters['via'] === 'counter', fn (Builder $q) => $q->whereNull('eclab_no'))
                ->when($this->filters['via'] === 'eclab', fn (Builder $q) => $q->whereNotNull('eclab_no'))));
    }
}
