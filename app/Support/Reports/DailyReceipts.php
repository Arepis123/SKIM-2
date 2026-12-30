<?php

namespace App\Support\Reports;

use App\Models\Receipt;
use App\Support\ReceiptFees;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Finance: the receipts of a day, or of the days chosen, for one or more payment types, as Finance asked in place of
 * legacy's daily report (28 Dec 2026). Its first columns are legacy's, in the same order and with their names (30 Dec
 * 2026); SKIM's own come after. A cancelled receipt is listed, since its number was used, but without amounts: the
 * columns add up to the figures above.
 */
class DailyReceipts extends Report
{
    public const KEY = 'daily-receipts';

    public const CODE = 'FN01';

    public const MODULE = 'finance';

    public const NAME = 'Daily report of payments received';

    public const EXPORTS_NUMBERED = true;

    public const DESCRIPTION = 'The receipts of a day or a period, by payment type, with their totals.';

    /** The most days the chart shows one by one; a longer period is by month. */
    private const CHART_DAYS = 31;

    /** @var Collection<int, object>|null */
    private ?Collection $received = null;

    public function fields(): array
    {
        $today = today()->toDateString();

        return [
            'period' => ['label' => 'Receipt date', 'type' => 'range', 'default' => ['start' => $today, 'end' => $today],
                'presets' => 'today yesterday thisWeek last7Days thisMonth yearToDate allTime'],
            'types' => ['label' => 'Payment types', 'type' => 'multiple', 'options' => array_map(fn (array $type): string => $type['label'], Receipt::types()),
                'placeholder' => 'All payment types', 'default' => []],
            'status' => ['label' => 'Status', 'type' => 'select', 'options' => ['all' => 'Issued and cancelled'] + Receipt::STATUSES, 'default' => 'all'],
        ];
    }

    /** Discount only when there is one: receipts seldom have it. */
    public function columns(): array
    {
        return array_values(array_filter([
            ['label' => 'Date received'],
            ['label' => 'Payment type'],
            ['label' => 'Company'],
            ['label' => 'FCL', 'align' => 'end'],
            ['label' => 'Nationality'],
            ['label' => 'OR no.'],
            ['label' => 'Total payment collected (RM)', 'align' => 'end'],
            ['label' => 'Before SST (RM)', 'align' => 'end'],
            ['label' => 'SST (RM)', 'align' => 'end'],
            $this->hasDiscounts() ? ['label' => 'Discount (RM)', 'align' => 'end'] : null,
            ['label' => 'Status'],
            ['label' => 'Paid by'],
            ['label' => 'Payment reference'],
            ['label' => 'CLAB ID'],
        ]));
    }

    /** By date, then in the order they were issued. */
    public function query(): Builder
    {
        return $this->receipts()->with('contractor:id,clab_id')->orderBy('receipts.received_on')->orderBy('receipts.number');
    }

    public function cells(object $row): array
    {
        $money = fn (string $column): ?float => $row->isCancelled() ? null : (float) $row->{$column};

        return [
            ['date' => $row->received_on],
            $row->typeLabel(),
            $row->received_from,
            $row->workers_count,
            $row->country,
            ['text' => $row->receipt_no, 'href' => route('finance.receipts.show', $row), 'nowrap' => true],
            $money('total'),
            $money('amount'),
            $money('sst'),
            ...($this->hasDiscounts() ? [(float) $row->discount ? $money('discount') : null] : []),
            ['text' => $row->statusLabel(), 'color' => $row->statusColor()],
            $row->methodLabel(),
            $row->payment_ref,
            $row->contractor?->clab_id,
        ];
    }

    public function shownFor(): array
    {
        $types = array_map(fn (string $type): string => Receipt::TYPES[$type]['label'], $this->filters['types']);

        return [
            ($this->filters['status'] === 'all' ? 'Receipts' : Receipt::STATUSES[$this->filters['status']].' receipts').' dated '.($this->daysInWords('period') ?? 'any day'),
            $types === [] ? 'all payment types' : implode(', ', $types),
        ];
    }

    /** What the receipts come to, without the cancelled ones. */
    public function summary(): array
    {
        $received = $this->received();
        $rm = fn (string $column): string => 'RM '.number_format($this->sum($received, $column), 2);

        return array_values(array_filter([
            ['label' => 'Receipts issued', 'value' => (int) $received->sum('receipts')],
            ['label' => 'Before service tax', 'value' => $rm('amount')],
            ['label' => 'Service tax', 'value' => $rm('sst')],
            $this->hasDiscounts() ? ['label' => 'Discount', 'value' => $rm('discount')] : null,
            ['label' => 'Total received', 'value' => $rm('total')],
            ['label' => 'Cancelled', 'value' => $this->receipts()->whereNotNull('receipts.cancelled_at')->count(), 'tone' => 'expired'],
        ]));
    }

    /** What was received for each payment type; and each day, or each month of a longer period. */
    public function charts(): array
    {
        $received = $this->received();
        $charts = [[
            'key' => 'types',
            'title' => 'Received by payment type',
            'description' => 'RM, with SST and less any discount.',
            'layout' => 'group',
            'horizontal' => true,
            'series' => ['total' => ['label' => 'RM', 'color' => 'teal']],
            'rows' => $received->groupBy('payment_type')->map(fn (Collection $days, string $type): array => [
                'label' => Receipt::TYPES[$type]['label'] ?? $type,
                'title' => (Receipt::TYPES[$type]['label'] ?? $type).': '.$days->sum('receipts').' '.str('receipt')->plural($days->sum('receipts')),
                'total' => $this->sum($days, 'total'),
            ])->sortByDesc('total')->values()->all(),
        ]];

        $days = $received->pluck('day')->unique()->sort()->values();
        if ($days->count() < 2) {
            return $charts;
        }

        // Every day or month between the first and the last, so one without receipts shows as a gap
        $byDay = CarbonImmutable::parse($days->first())->diffInDays($days->last()) < self::CHART_DAYS;
        $totals = $received->groupBy(fn (object $row): string => substr($row->day, 0, $byDay ? 10 : 7))->map(fn (Collection $rows): float => $this->sum($rows, 'total'));
        $rows = [];
        for ($at = CarbonImmutable::parse($byDay ? $days->first() : substr($days->first(), 0, 7).'-01'); $at->toDateString() <= $days->last(); $at = $byDay ? $at->addDay() : $at->addMonth()) {
            $rows[] = ($byDay ? ['label' => $at->format('j M'), 'title' => $at->format('l, j F Y')] : ['month' => $at->toDateString()])
                + ['total' => $totals[$at->format($byDay ? 'Y-m-d' : 'Y-m')] ?? 0.0];
        }

        return [...$charts, [
            'key' => $byDay ? 'days' : 'months',
            'title' => $byDay ? 'Received each day' : 'Received each month',
            'description' => 'RM, by the date of the receipt.',
            'layout' => 'group',
            'index' => $byDay ? 'label' : 'month',
            'series' => ['total' => ['label' => 'RM', 'color' => 'teal']],
            'rows' => $rows,
        ]];
    }

    private function hasDiscounts(): bool
    {
        return $this->sum($this->received(), 'discount') > 0;
    }

    /** The receipts the filters give, cancelled ones too. */
    private function receipts(): Builder
    {
        return Receipt::query()
            ->receivedBetween(...$this->days('period'))
            ->when($this->filters['types'], fn (Builder $query, array $types) => $query->whereIn('receipts.payment_type', $types))
            ->when($this->filters['status'] === 'issued', fn (Builder $query) => $query->issued())
            ->when($this->filters['status'] === 'cancelled', fn (Builder $query) => $query->whereNotNull('receipts.cancelled_at'));
    }

    /**
     * What was received each day for each payment type, without cancelled receipts, loaded once.
     *
     * @return Collection<int, object{day: string, payment_type: string, receipts: int, amount: string, sst: string, discount: string, total: string}>
     */
    private function received(): Collection
    {
        return $this->received ??= $this->receipts()->issued()->toBase()
            ->selectRaw('received_on, payment_type, count(*) as receipts, sum(amount) as amount, sum(sst) as sst, sum(discount) as discount, sum(total) as total')
            ->groupBy('received_on', 'payment_type')->get()
            ->map(function (object $row): object {
                $row->day = substr((string) $row->received_on, 0, 10);

                return $row;
            });
    }

    /** @param  Collection<int, object>  $rows */
    private function sum(Collection $rows, string $column): float
    {
        return $rows->sum(fn (object $row): int => ReceiptFees::sen($row->{$column})) / 100;
    }
}
