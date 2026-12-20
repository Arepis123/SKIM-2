<?php

namespace App\Support\Reports;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Labour: how many active workers there are today, by contractor, nationality or substatus, Normal and Outsource
 * apart. Workers CLAB holds count under CLAB, as their contractor.
 */
class WorkerHeadcount extends Report
{
    public const KEY = 'worker-headcount';

    public const CODE = 'LB01';

    public const MODULE = 'labour';

    public const NAME = 'Worker headcount';

    public const DESCRIPTION = 'Active workers today, by contractor, nationality or substatus.';

    /** Groups drawn on the chart. */
    private const CHART_GROUPS = 10;

    private const GROUPS = ['contractor' => 'Contractor', 'nationality' => 'Nationality', 'substatus' => 'Substatus'];

    public function fields(): array
    {
        return [
            'group' => ['label' => 'Group by', 'type' => 'select', 'options' => self::GROUPS, 'default' => 'contractor'],
        ];
    }

    public function columns(): array
    {
        return [
            ...($this->filters['group'] === 'contractor' ? [['label' => 'CLAB ID']] : []),
            ['label' => self::GROUPS[$this->filters['group']]],
            ['label' => 'Normal', 'align' => 'end'],
            ['label' => 'Outsource', 'align' => 'end'],
            ['label' => 'Total', 'align' => 'end'],
        ];
    }

    /** One row per group, the largest first. */
    public function query(): Builder
    {
        $query = $this->activeWorkers()
            ->selectRaw("sum(case when workers.type = 'normal' then 1 else 0 end) as normal")
            ->selectRaw("sum(case when workers.type = 'outsource' then 1 else 0 end) as outsource")
            ->selectRaw('count(*) as total')
            ->orderByDesc('total');

        return match ($this->filters['group']) {
            'contractor' => $query->leftJoin('contractors', 'contractors.id', '=', 'workers.contractor_id')
                ->addSelect('workers.contractor_id as group_id', 'contractors.clab_id', 'contractors.name as label')
                ->groupBy('workers.contractor_id', 'contractors.clab_id', 'contractors.name')
                ->orderBy('contractors.name')->orderBy('workers.contractor_id'),
            default => $query->addSelect("workers.{$this->filters['group']} as label")
                ->groupBy("workers.{$this->filters['group']}")
                ->orderBy("workers.{$this->filters['group']}"),
        };
    }

    public function cells(object $row): array
    {
        $none = match ($this->filters['group']) {
            'contractor' => 'No contractor',
            'nationality' => 'Not recorded',
            default => 'Unknown',
        };

        return [
            ...($this->filters['group'] === 'contractor' ? [$row->clab_id] : []),
            $row->label ?: $none,
            (int) $row->normal,
            (int) $row->outsource,
            (int) $row->total,
        ];
    }

    public function shownFor(): array
    {
        return ['Active workers', 'as of '.today()->format('d M Y'), 'by '.str(self::GROUPS[$this->filters['group']])->lower()];
    }

    public function summary(): array
    {
        $totals = $this->activeWorkers()
            ->selectRaw('count(*) as total')
            ->selectRaw("sum(case when workers.type = 'normal' then 1 else 0 end) as normal")
            ->selectRaw("sum(case when workers.type = 'outsource' then 1 else 0 end) as outsource")
            ->first();

        return [
            ['label' => 'Active workers', 'value' => (int) $totals->total],
            ['label' => 'Normal', 'value' => (int) $totals->normal],
            ['label' => 'Outsource', 'value' => (int) $totals->outsource],
            ['label' => str(self::GROUPS[$this->filters['group']])->plural()->toString(), 'value' => $this->count()],
        ];
    }

    /** The largest groups, Normal and Outsource stacked: ten at most, the rest left to the table. */
    public function charts(): array
    {
        $groups = $this->count();
        $plural = str(self::GROUPS[$this->filters['group']])->plural()->lower()->toString();

        return [[
            'key' => 'largest',
            'title' => $groups > self::CHART_GROUPS ? 'The '.self::CHART_GROUPS." largest {$plural}" : 'By '.str(self::GROUPS[$this->filters['group']])->lower(),
            'description' => $groups > self::CHART_GROUPS
                ? 'Active workers in the '.self::CHART_GROUPS." {$plural} with the most, of ".number_format($groups).'. The rest are in the report.'
                : "Active workers in each of the {$groups} {$plural}.",
            'layout' => 'stack',
            'horizontal' => true,
            'series' => ['normal' => ['label' => 'Normal', 'color' => 'indigo'], 'outsource' => ['label' => 'Outsource', 'color' => 'amber']],
            'rows' => $this->query()->limit(self::CHART_GROUPS)->get()->map(function (object $row) {
                $label = $this->cells($row)[$this->filters['group'] === 'contractor' ? 1 : 0];

                return ['label' => str($label)->limit(22)->toString(), 'title' => $label, 'normal' => (int) $row->normal, 'outsource' => (int) $row->outsource];
            })->all(),
        ]];
    }

    private function activeWorkers(): Builder
    {
        return DB::table('workers')->where('workers.status', 'active');
    }
}
