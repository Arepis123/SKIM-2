<?php

namespace App\Support\Reports;

use App\Models\VdrBatchWorker;
use App\Models\Worker;
use App\Support\VdrBiodata;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * VDR: each worker applied for in the batches submitted to FWCMS in the days chosen, with their visa, arrival, handover
 * and work permit (PLKS), and where they stand now (VdrBatchWorker::standing()).
 */
class VdrWorkerProgress extends Report
{
    public const KEY = 'vdr-worker-progress';

    public const CODE = 'VD02';

    public const MODULE = 'vdr';

    public const NAME = 'VDR workers';

    public const DESCRIPTION = 'Each worker submitted to FWCMS: visa, arrival, handover and work permit, and where they stand.';

    /** Where a worker stands, in order, as STANDING_SQL tells: named as on the batch page. */
    private const STANDINGS = [
        'submitted' => 'Waiting for visa',
        'visa_approved' => 'Still to arrive',
        'arrived' => 'Arrived',
        'handed_over' => 'Handed over',
        'jim_submitted' => 'Submitted to JIM',
        'jim_received' => 'Received from JIM',
        'green_card' => 'Green card received',
        'no_plks' => 'No PLKS',
        'no_green_card' => 'No green card',
        'ptm' => 'PTM',
        'ended' => 'Batch rejected or closed',
    ];

    /** VdrBatchWorker::standing() in SQL, with the batch joined. */
    private const STANDING_SQL = "case when vdr_batch_workers.is_ptm = 1 then 'ptm'
        when vdr_batch_workers.green_card_received_at is not null then 'green_card'
        when vdr_batch_workers.no_green_card_at is not null then 'no_green_card'
        when vdr_batch_workers.no_plks_at is not null then 'no_plks'
        when vdr_batch_workers.plks_printed_at is not null then 'jim_received'
        when vdr_batch_workers.jim_submitted_at is not null then 'jim_submitted'
        when vdr_batch_workers.handed_over_at is not null then 'handed_over'
        when vdr_batch_workers.entry_date is not null then 'arrived'
        when vdr_batches.status not in ('submitted', 'visa_approved', 'arrived', 'handed_over', 'jim_submitted', 'jim_received') then 'ended'
        when vdr_batch_workers.cv_printed_at is not null or vdr_batch_workers.evisa_printed_at is not null then 'visa_approved'
        else 'submitted' end";

    /** @var Collection<int, object>|null */
    private ?Collection $counts = null;

    public function fields(): array
    {
        return [
            'period' => ['label' => 'Submitted to FWCMS', 'type' => 'range',
                'default' => ['start' => today()->startOfYear()->toDateString(), 'end' => today()->toDateString()]],
            'type' => ['label' => 'Worker type', 'type' => 'select', 'options' => ['all' => 'Normal and Outsource'] + Worker::TYPES, 'default' => 'all'],
            'biodata' => ['label' => 'Biodata type', 'type' => 'select', 'options' => ['all' => 'Any'] + VdrBiodata::TYPES, 'default' => 'all'],
            'country' => ['label' => 'Country', 'type' => 'select', 'options' => ['all' => 'Any'] + array_combine(VdrBiodata::COUNTRIES, VdrBiodata::COUNTRIES), 'default' => 'all'],
            'standing' => ['label' => 'Status', 'type' => 'select', 'options' => ['all' => 'Any'] + self::STANDINGS, 'default' => 'all'],
        ];
    }

    public function columns(): array
    {
        return [
            ['label' => 'Worker'],
            ['label' => 'Passport no.'],
            ['label' => 'Contractor'],
            ['label' => 'Type'],
            ['label' => 'Batch'],
            ['label' => 'Country'],
            ['label' => 'Biodata type'],
            ['label' => 'Visa'],
            ['label' => 'Arrived'],
            ['label' => 'Handed over'],
            ['label' => 'Received from JIM'],
            ['label' => 'Status'],
        ];
    }

    /** The latest batch submitted first, its workers by name. */
    public function query(): Builder
    {
        return $this->workers()
            ->select('vdr_batch_workers.*')
            ->with('batch.workorder.contractor')
            ->orderByDesc('vdr_batches.fwcms_submitted_at')
            ->orderByDesc('vdr_batches.id')
            ->orderBy('vdr_batch_workers.name')
            ->orderBy('vdr_batch_workers.id');
    }

    public function cells(object $row): array
    {
        $standing = $row->standing($row->batch) ?? ['label' => $row->batch->stageLabel(), 'color' => $row->batch->stageColor()];

        return [
            $row->name,
            $row->passport_no,
            $row->batch->workorder->contractor?->name,
            $row->batch->workorder->workerTypeLabel(),
            ['text' => (string) $row->batch->batch_no, 'href' => route('vdr.batches.show', $row->batch)],
            $row->batch->country,
            $row->biodataTypeLabel(),
            ['date' => $row->visaPrintedAt()],
            ['date' => $row->entry_date],
            ['date' => $row->handed_over_at],
            ['date' => $row->plks_printed_at],
            ['text' => $standing['label'], 'color' => $standing['color']],
        ];
    }

    public function shownFor(): array
    {
        return array_values(array_filter([
            ($this->filters['type'] === 'all' ? 'Workers' : Worker::TYPES[$this->filters['type']].' workers').' submitted to FWCMS '.($this->daysInWords('period') ?? 'at any time'),
            $this->filters['country'] === 'all' ? null : 'from '.$this->filters['country'],
            $this->filters['biodata'] === 'all' ? 'any biodata' : VdrBiodata::TYPES[$this->filters['biodata']],
            $this->filters['standing'] === 'all' ? 'any status' : 'status: '.self::STANDINGS[$this->filters['standing']],
        ]));
    }

    /** How many got as far as each step, and how many did not turn up. */
    public function summary(): array
    {
        $counts = $this->counts();

        return [
            ['label' => 'Workers', 'value' => (int) $counts->sum('workers')],
            ['label' => 'With a visa', 'value' => (int) $counts->sum('with_visa')],
            ['label' => 'Arrived', 'value' => (int) $counts->sum('came')],
            ['label' => 'Handed over', 'value' => (int) $counts->sum('given')],
            ['label' => 'Received from JIM', 'value' => (int) $counts->sum('permits')],
            ['label' => 'PTM', 'value' => (int) $counts->where('standing', 'ptm')->sum('workers'), 'tone' => 'expired'],
        ];
    }

    /** Where the workers stand now, each bar split by who prepared their biodata. */
    public function charts(): array
    {
        $counts = $this->counts();
        $series = array_combine(array_keys(VdrBiodata::SOURCES), array_map(fn (array $source, string $color) => ['label' => $source['label'], 'color' => $color], VdrBiodata::SOURCES, self::CHART_COLORS));

        return [[
            'key' => 'standing',
            'title' => 'Where the workers stand',
            'description' => 'Now, by who prepared their biodata, for Normal and Outsource workers alike.',
            'layout' => 'stack',
            'horizontal' => true,
            'series' => $series,
            'rows' => collect(self::STANDINGS)->filter(fn (string $label, string $standing) => $counts->contains('standing', $standing))
                ->map(fn (string $label, string $standing) => ['label' => $label, 'title' => $label]
                    + array_map(fn (string $source) => (int) $counts->where('standing', $standing)->filter(fn (object $row) => VdrBiodata::sourceOf($row->biodata_type) === $source)->sum('workers'), array_combine(array_keys($series), array_keys($series))))
                ->values()->all(),
        ]];
    }

    /**
     * The workers by where they stand and their biodata, with how many got as far as each step, counted once.
     *
     * @return Collection<int, object>
     */
    private function counts(): Collection
    {
        return $this->counts ??= $this->workers()
            ->selectRaw(self::STANDING_SQL.' as standing, vdr_batch_workers.biodata_type, count(*) as workers')
            ->selectRaw('sum(case when vdr_batch_workers.cv_printed_at is not null or vdr_batch_workers.evisa_printed_at is not null then 1 else 0 end) as with_visa')
            ->selectRaw('sum(case when vdr_batch_workers.entry_date is not null then 1 else 0 end) as came')
            ->selectRaw('sum(case when vdr_batch_workers.handed_over_at is not null then 1 else 0 end) as given')
            ->selectRaw('sum(case when vdr_batch_workers.plks_printed_at is not null then 1 else 0 end) as permits')
            ->groupBy('standing', 'vdr_batch_workers.biodata_type')
            ->toBase()->get();
    }

    /** Workers in batches submitted to FWCMS in the days chosen. */
    private function workers(): Builder
    {
        [$from, $to] = $this->days('period');

        return VdrBatchWorker::query()
            ->join('vdr_batches', 'vdr_batches.id', '=', 'vdr_batch_workers.vdr_batch_id')
            ->whereNotNull('vdr_batches.fwcms_submitted_at')
            ->when($from, fn (Builder $query) => $query->where('vdr_batches.fwcms_submitted_at', '>=', $from))
            ->when($to, fn (Builder $query) => $query->where('vdr_batches.fwcms_submitted_at', '<=', $to))
            ->when($this->filters['type'] !== 'all', fn (Builder $query) => $query->whereHas('batch.workorder', fn (Builder $workorder) => $workorder->where('worker_type', $this->filters['type'])))
            ->when($this->filters['country'] !== 'all', fn (Builder $query) => $query->where('vdr_batches.country', $this->filters['country']))
            ->when($this->filters['biodata'] !== 'all', fn (Builder $query) => $query->where('vdr_batch_workers.biodata_type', $this->filters['biodata']))
            ->when($this->filters['standing'] !== 'all', fn (Builder $query) => $query->whereRaw('('.self::STANDING_SQL.') = ?', [$this->filters['standing']]));
    }
}
