<?php

namespace App\Support\Reports;

use App\Models\Contractor;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;

/**
 * One report in Report (the menu's Report page, App\Livewire\Reports\Index): its code, the module it belongs to, its
 * filters, columns and rows. Only users who open its module see it (the user, 20 Dec 2026). The page shows it a page
 * at a time, prints it (ReportPrintController) and exports it as CSV for Excel, all from the same cells.
 *
 * A cell is text, a number or null (none), or an array: text or date, with href (a link on screen), expiry (a date
 * coloured red when past, amber within 60 days, as x-expiry-date), color (a badge) or nowrap (a number to keep on one
 * line in print, as dates are).
 */
abstract class Report
{
    /**
     * Every report, in the menu's module order.
     *
     * @var list<class-string<Report>>
     */
    public const ALL = [
        MembershipCidbExpiry::class,
        WorkerHeadcount::class,
        PermitPassportExpiry::class,
        VdrQuotaUsage::class,
        VdrWorkerProgress::class,
        FirstWorkPermits::class,
        OutsourceRenewals::class,
        PlksRenewals::class,
        DailyReceipts::class,
    ];

    /** In the page's address, e.g. /reports/worker-headcount. */
    public const KEY = '';

    /** Shown beside its name, e.g. LB01: the module's letters and a number. */
    public const CODE = '';

    /** A User::MODULES key: only those who open it see the report. */
    public const MODULE = '';

    public const NAME = '';

    public const DESCRIPTION = '';

    /** Whether its CSV starts with "No." too, as the page and the print do. */
    public const EXPORTS_NUMBERED = false;

    /** Rows on a page on screen. */
    public const PER_PAGE = 50;

    /** The most rows printed: more is for Excel. */
    public const PRINT_LIMIT = 1000;

    /**
     * The charts' colours, in the order series take them. Checked for colour-blind readers in light and dark mode (each
     * pair at least 11 apart in OKLab, ×100, under protan, deutan and tritan vision); the classes are in the chart's view.
     */
    public const CHART_COLORS = ['indigo', 'amber', 'teal'];

    /** For the expiry reports: already expired, or expired or expiring by a number of days from today. */
    protected const EXPIRY_WINDOWS = ['expired' => 'Already expired', '30' => 'Within 30 days', '60' => 'Within 60 days', '90' => 'Within 90 days'];

    /** @var array<string, mixed> the filters asked for, each checked against its field, or else the field's default */
    public readonly array $filters;

    /** @param  array<string, mixed>  $filters */
    public function __construct(array $filters = [])
    {
        $this->filters = $this->clean($filters);
    }

    /** @return class-string<Report>|null */
    public static function find(string $key): ?string
    {
        foreach (self::ALL as $report) {
            if ($report::KEY === $key) {
                return $report;
            }
        }

        return null;
    }

    /**
     * The reports of the modules $user opens, by module in menu order (User::MODULES), each module's by code. A module
     * without reports is left out.
     *
     * @return array<string, list<class-string<Report>>>
     */
    public static function byModuleFor(User $user): array
    {
        $byModule = array_fill_keys(array_keys(User::MODULES), []);

        foreach (self::ALL as $report) {
            if ($user->canOpen($report::MODULE)) {
                $byModule[$report::MODULE][] = $report;
            }
        }

        return array_filter(array_map(function (array $reports): array {
            usort($reports, fn (string $a, string $b) => strnatcmp($a::CODE, $b::CODE));

            return $reports;
        }, $byModule));
    }

    /**
     * The filters: a select (options: value => label), a select of several (none picked is all of them, as its placeholder
     * says) or a range of days (start and end; presets: Flux's date picker's, if not the usual ones), each with its default.
     *
     * @return array<string, array{label: string, type: 'select'|'multiple'|'range', options?: array<string, string>, placeholder?: string, presets?: string, default: mixed}>
     */
    abstract public function fields(): array;

    /**
     * The columns after "No.": label, and align "end" for figures.
     *
     * @return list<array{label: string, align?: string}>
     */
    abstract public function columns(): array;

    /** The rows, in order: ordered down to a unique column, so they export in chunks without repeats. */
    abstract public function query(): EloquentBuilder|QueryBuilder;

    /**
     * One row's cells, one per column.
     *
     * @return list<mixed>
     */
    abstract public function cells(object $row): array;

    /**
     * What the rows are, in words, for "Data shown for".
     *
     * @return list<string>
     */
    abstract public function shownFor(): array;

    /** For the Activity Logs: the report and its rows exported or printed ($how), and what they were shown for. */
    public function loggedAs(int $count, string $how): string
    {
        return static::NAME.' ('.static::CODE."): {$count} ".str('row')->plural($count)." ({$how}), ".implode(', ', $this->shownFor());
    }

    /** "Data shown for" for the page and the print: its parts joined, a hyphenated word such as e-CLAB kept on one line. */
    public function shownForHtml(): HtmlString
    {
        return new HtmlString(preg_replace('/\S+-\S+/', '<span class="report-nowrap">$0</span>', e(implode(', ', $this->shownFor()))));
    }

    /**
     * Figures above the table, for every row and not just the page shown.
     *
     * @return list<array{label: string, value: int|string, tone?: string}>
     */
    public function summary(): array
    {
        return [];
    }

    /**
     * The charts on the Visualisation tab, for the rows the filters give: a title and a line saying what it shows; its
     * layout (bars stacked or side by side, or a line), across (horizontal) or upright; its series, each with a label
     * and a colour (CHART_COLORS); and its rows, each a label on the axis, a title for the tooltip and a figure per
     * series. index "month" when the labels are months (a first of the month, "2026-12-01").
     *
     * @return list<array{key: string, title: string, description: string, layout: 'stack'|'group'|'line', horizontal?: bool, index?: 'label'|'month', series: array<string, array{label: string, color: string}>, rows: list<array<string, mixed>>}>
     */
    public function charts(): array
    {
        return [];
    }

    public function paginate(): LengthAwarePaginator
    {
        return $this->query()->paginate(self::PER_PAGE);
    }

    /** How many rows there are: a grouped report counts its groups. */
    public function count(): int
    {
        $query = $this->query();

        return ($query instanceof EloquentBuilder ? $query->toBase() : $query)->getCountForPagination();
    }

    /**
     * The rows to print: up to PRINT_LIMIT.
     *
     * @return Collection<int, object>
     */
    public function printRows(): Collection
    {
        return collect($this->query()->limit(self::PRINT_LIMIT)->get()->all());
    }

    /**
     * Every row, a chunk at a time, for Excel.
     *
     * @return iterable<int, object>
     */
    public function everyRow(): iterable
    {
        return $this->query()->lazy(500);
    }

    /** A cell as printed: dates as "20 Dec 2026", figures with thousands separators, and RM (a float) with its cents. */
    public static function printed(mixed $cell): string
    {
        $value = self::value($cell);

        return match (true) {
            $value === null || $value === '' => '—',
            $value instanceof CarbonInterface => $value->format('d M Y'),
            is_int($value) => number_format($value),
            is_float($value) => number_format($value, 2),
            default => (string) $value,
        };
    }

    /** A cell for Excel: dates as 2026-12-20 so Excel reads them as dates, figures as they are. */
    public static function exported(mixed $cell): string|int|float|null
    {
        $value = self::value($cell);

        return $value instanceof CarbonInterface ? $value->format('Y-m-d') : $value;
    }

    /** A cell's text or date. */
    public static function value(mixed $cell): mixed
    {
        return is_array($cell) ? ($cell['date'] ?? $cell['text'] ?? null) : $cell;
    }

    /** Whether a cell stays on one line in print: a date, or one with nowrap. */
    public static function isNowrap(mixed $cell): bool
    {
        return self::value($cell) instanceof CarbonInterface || (is_array($cell) && ($cell['nowrap'] ?? false));
    }

    /** An expiry date's tone: "expired" when past, "soon" within 60 days, as x-expiry-date. */
    public static function expiryTone(mixed $cell): ?string
    {
        return is_array($cell) && ($cell['expiry'] ?? false) ? Contractor::expiryTone($cell['date'] ?? null) : null;
    }

    /** A date coloured as an expiry date. */
    protected function expiryCell(?CarbonInterface $date): array
    {
        return ['date' => $date, 'expiry' => true];
    }

    /** Rows whose $column date has expired, or by the EXPIRY_WINDOWS chosen as $field, expired or expiring by then. */
    protected function expiring(EloquentBuilder|QueryBuilder $query, string $column, string $field = 'within'): EloquentBuilder|QueryBuilder
    {
        return $this->filters[$field] === 'expired'
            ? $query->where($column, '<', today())
            : $query->where($column, '<=', today()->addDays((int) $this->filters[$field]));
    }

    /**
     * The bars of an expiry chart: already expired, then each month to the end of the days chosen; for those already
     * expired, how long ago. Each with its first and last day (the first open for the oldest).
     *
     * @return list<array{label: string, title: string, from: ?CarbonInterface, to: CarbonInterface}>
     */
    protected function expiryBuckets(string $field = 'within'): array
    {
        $today = today();

        if ($this->filters[$field] === 'expired') {
            return [
                ['label' => 'Over a year ago', 'title' => 'Expired over a year ago', 'from' => null, 'to' => $today->copy()->subYear()->subDay()],
                ['label' => '6–12 months ago', 'title' => 'Expired 6 to 12 months ago', 'from' => $today->copy()->subYear(), 'to' => $today->copy()->subMonths(6)->subDay()],
                ['label' => '3–6 months ago', 'title' => 'Expired 3 to 6 months ago', 'from' => $today->copy()->subMonths(6), 'to' => $today->copy()->subMonths(3)->subDay()],
                ['label' => '1–3 months ago', 'title' => 'Expired 1 to 3 months ago', 'from' => $today->copy()->subMonths(3), 'to' => $today->copy()->subMonth()->subDay()],
                ['label' => 'Under a month ago', 'title' => 'Expired in the last month', 'from' => $today->copy()->subMonth(), 'to' => $today->copy()->subDay()],
            ];
        }

        $until = $today->copy()->addDays((int) $this->filters[$field]);
        $buckets = [['label' => 'Expired', 'title' => 'Already expired', 'from' => null, 'to' => $today->copy()->subDay()]];

        for ($month = $today->copy()->startOfMonth(); $month->lte($until); $month->addMonth()) {
            $buckets[] = [
                'label' => $month->format('M Y'),
                'title' => 'Expiring in '.$month->format('F Y').($month->isSameMonth($until) && ! $until->isLastOfMonth() ? ', to '.$until->format('d M') : ''),
                'from' => $month->lt($today) ? $today->copy() : $month->copy(),
                'to' => $month->copy()->endOfMonth()->startOfDay()->min($until),
            ];
        }

        return $buckets;
    }

    /**
     * How many of $query have each of $dates (key => column) in each of the expiryBuckets: one row per bucket, with
     * its label and title and a figure per date, counted in one query.
     *
     * @param  array<string, string>  $dates
     * @return list<array<string, mixed>>
     */
    protected function expiryRows(EloquentBuilder|QueryBuilder $query, array $dates): array
    {
        $buckets = $this->expiryBuckets();
        $query = $query instanceof EloquentBuilder ? $query->toBase() : $query;

        foreach ($buckets as $i => $bucket) {
            foreach ($dates as $key => $column) {
                $from = $bucket['from'] ? "{$column} >= ? and " : '';
                $query->selectRaw("sum(case when {$from}{$column} <= ? then 1 else 0 end) as b{$i}_{$key}", array_values(array_filter([$bucket['from'], $bucket['to']])));
            }
        }

        $counts = $query->first();

        return array_map(fn (int $i) => ['label' => $buckets[$i]['label'], 'title' => $buckets[$i]['title']]
            + array_map(fn (string $key) => (int) $counts->{"b{$i}_{$key}"}, array_combine(array_keys($dates), array_keys($dates))), array_keys($buckets));
    }

    /** "already expired", or "expired or expiring within 60 days". */
    protected function expiringInWords(string $field = 'within'): string
    {
        return $this->filters[$field] === 'expired' ? 'already expired' : 'expired or expiring within '.$this->filters[$field].' days';
    }

    /**
     * A range filter's first and last day, either open.
     *
     * @return array{0: ?CarbonImmutable, 1: ?CarbonImmutable}
     */
    protected function days(string $field): array
    {
        $range = $this->filters[$field] ?? null;

        return [self::day($range['start'] ?? null), self::day($range['end'] ?? null)];
    }

    /** A range of days in words: "1 Jan 2026 to 20 Dec 2026", "20 Dec 2026" for one day, "from 1 Jan 2026", or null for any time. */
    protected function daysInWords(string $field): ?string
    {
        [$from, $to] = $this->days($field);

        return match (true) {
            $from && $to && $from->equalTo($to) => $from->format('d M Y'),
            $from && $to => $from->format('d M Y').' to '.$to->format('d M Y'),
            (bool) $from => 'from '.$from->format('d M Y'),
            (bool) $to => 'until '.$to->format('d M Y'),
            default => null,
        };
    }

    /**
     * $rows by the month of their $date, for a chart: each month of the range $field, one without rows empty. A range
     * open at the start begins with the first month that has rows.
     *
     * @param  Collection<int, object>  $rows
     * @return Collection<string, Collection<int, object>> by the first of the month, "2026-12-01"
     */
    protected function byMonth(Collection $rows, string $date, string $field): Collection
    {
        $byMonth = $rows->groupBy(fn (object $row) => substr($row->{$date}, 0, 7).'-01');
        [$from, $to] = $this->days($field);
        $last = ($to ?? CarbonImmutable::today())->startOfMonth();

        $months = collect();
        for ($month = ($from ?? CarbonImmutable::parse($byMonth->keys()->min() ?? 'today'))->startOfMonth(); $month->lte($last); $month = $month->addMonth()) {
            $months[$month->toDateString()] = $byMonth->get($month->toDateString(), collect());
        }

        return $months;
    }

    /** Whole days from one date to another, as the database gives them. */
    protected static function daysBetween(string $from, string $to): int
    {
        return (int) CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to));
    }

    /**
     * Each field's value as asked, when it is one of its options (or some of them) or a range of real days; otherwise its
     * default. A range cleared on the page (null) stays cleared: any time.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function clean(array $filters): array
    {
        $clean = [];

        foreach ($this->fields() as $key => $field) {
            $value = $filters[$key] ?? null;

            $clean[$key] = match ($field['type']) {
                'range' => match (true) {
                    ! array_key_exists($key, $filters) => $field['default'],
                    is_array($value) && (self::day($value['start'] ?? null) || self::day($value['end'] ?? null)) => [
                        'start' => self::day($value['start'] ?? null)?->toDateString(),
                        'end' => self::day($value['end'] ?? null)?->toDateString(),
                    ],
                    default => null,
                },
                'multiple' => is_array($value) ? array_values(array_intersect(array_keys($field['options']), $value)) : $field['default'],
                default => is_string($value) && array_key_exists($value, $field['options']) ? $value : $field['default'],
            };
        }

        return $clean;
    }

    private static function day(mixed $value): ?CarbonImmutable
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)
            ? CarbonImmutable::createFromFormat('!Y-m-d', $value)
            : null;
    }
}
