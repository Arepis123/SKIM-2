{{--
    A report from the Report page, laid out to print (A4 landscape, ReportPrintController): its name, what the rows
    are, the figures for every row, then the rows themselves, up to Report::PRINT_LIMIT. The toolbar is screen-only.
--}}
<!DOCTYPE html>
<html lang="en">
<head>
    @include('partials.head', ['title' => $report::NAME])
</head>
<body class="letter-body">
    <div class="letter-toolbar">
        <flux:text>{{ $report::NAME }} ({{ $report::CODE }})</flux:text>
        <div class="letter-toolbar-actions">
            <flux:button size="sm" variant="filled" x-data x-on:click="window.close()">Close</flux:button>
            <flux:button size="sm" variant="primary" x-data x-on:click="window.print()">Print</flux:button>
        </div>
    </div>

    <article class="report-paper">
        <h1 class="report-paper-title">{{ $report::NAME }}</h1>
        <p class="report-paper-for">Data shown for: <strong>{{ $report->shownForHtml() }}</strong></p>

        @if ($summary = $report->summary())
            <p class="report-paper-summary">
                @foreach ($summary as $figure)
                    <span>{{ $figure['label'] }}: <strong>{{ is_int($figure['value']) ? number_format($figure['value']) : $figure['value'] }}</strong></span>
                @endforeach
            </p>
        @endif

        @php $columns = $report->columns(); @endphp
        <table class="letter-workers report-paper-table">
            <thead>
                <tr>
                    <th class="report-paper-end">No.</th>
                    @foreach ($columns as $column)
                        <th @class(['report-paper-end' => ($column['align'] ?? null) === 'end'])>{{ $column['label'] }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @forelse ($rows as $row)
                    <tr>
                        <td class="report-paper-end">{{ number_format($loop->iteration) }}</td>
                        @foreach ($report->cells($row) as $cell)
                            <td @class(['report-paper-end' => ($columns[$loop->index]['align'] ?? null) === 'end', 'report-nowrap' => \App\Support\Reports\Report::isNowrap($cell)])>{{ \App\Support\Reports\Report::printed($cell) }}</td>
                        @endforeach
                    </tr>
                @empty
                    <tr><td colspan="{{ count($columns) + 1 }}">No rows for these filters.</td></tr>
                @endforelse
            </tbody>
        </table>

        @if ($count > $rows->count())
            <p class="letter-muted">
                Printed the first {{ number_format($rows->count()) }} of {{ number_format($count) }} rows. Narrow the filters, or export it for Excel to get them all.
            </p>
        @endif

        <footer class="report-paper-foot">
            <span>Report code: <strong>{{ $report::CODE }}</strong></span>
            <span>Data as at: <strong>{{ now()->format('d M Y, g:i a') }}</strong> · Printed by {{ auth()->user()->name }}</span>
        </footer>
    </article>

    @fluxScripts
    <script>window.addEventListener('load', () => setTimeout(() => window.print(), 300));</script>
</body>
</html>
