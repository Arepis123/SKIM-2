{{-- One chart on the Visualisation tab (Report::charts): its legend when it has two series or more, the bars or the
     line, and every figure on hover. Colours: Report::CHART_COLORS, the same entity always the same colour. Keyed by
     its series too, so a filter that changes them draws it afresh (Flux keeps a chart's inner parts as they were). --}}
@php
    $colors = [
        'indigo' => ['mark' => 'text-indigo-600 dark:text-indigo-400', 'dot' => 'bg-indigo-600 dark:bg-indigo-400'],
        'amber' => ['mark' => 'text-amber-600', 'dot' => 'bg-amber-600'],
        'teal' => ['mark' => 'text-teal-600 dark:text-teal-400', 'dot' => 'bg-teal-600 dark:bg-teal-400'],
    ];
    $horizontal = $chart['horizontal'] ?? false;
    $months = ($chart['index'] ?? 'label') === 'month';
    $fields = array_keys($chart['series']);
    $empty = collect($chart['rows'])->every(fn (array $row) => collect($fields)->every(fn (string $field) => empty($row[$field])));
@endphp

<flux:card size="sm" class="report-chart" wire:key="chart-{{ $report }}-{{ $chart['key'] }}-{{ implode('-', $fields) }}">
    <div class="report-chart-head">
        <div>
            <flux:heading>{{ $chart['title'] }}</flux:heading>
            <flux:text class="card-header-text">{{ $chart['description'] }}</flux:text>
        </div>

        @if (count($fields) > 1)
            <div class="report-chart-legend">
                @foreach ($chart['series'] as $field => $series)
                    <div class="report-chart-key" wire:key="key-{{ $chart['key'] }}-{{ $field }}">
                        <span class="report-chart-dot {{ $colors[$series['color']]['dot'] }}"></span>
                        <flux:text size="sm">{{ $series['label'] }}</flux:text>
                    </div>
                @endforeach
            </div>
        @endif
    </div>

    @if ($empty)
        <div class="table-empty">
            <flux:text>Nothing to draw for these filters.</flux:text>
        </div>
    @else
        <flux:chart :value="$chart['rows']" :horizontal="$horizontal" class="report-chart-plot"
            :style="$horizontal ? 'height: '.(count($chart['rows']) * 2.25 + 2.5).'rem' : null">
            <flux:chart.svg>
                @if ($chart['layout'] === 'line')
                    @foreach ($chart['series'] as $field => $series)
                        <flux:chart.line :field="$field" :class="$colors[$series['color']]['mark']" />
                        <flux:chart.point :field="$field" :class="$colors[$series['color']]['mark']" />
                    @endforeach
                @elseif ($chart['layout'] === 'stack')
                    <flux:chart.stack width="60%" gap="2">
                        @foreach ($chart['series'] as $field => $series)
                            <flux:chart.bar :field="$field" :class="$colors[$series['color']]['mark']" />
                        @endforeach
                    </flux:chart.stack>
                @else
                    <flux:chart.group>
                        @foreach ($chart['series'] as $field => $series)
                            <flux:chart.bar :field="$field" :class="$colors[$series['color']]['mark']" />
                        @endforeach
                    </flux:chart.group>
                @endif

                {{-- The labels along the bars' side; the figures, with grid lines, along the other --}}
                <flux:chart.axis :axis="$horizontal ? 'y' : 'x'" :field="$months ? 'month' : 'label'" :format="$months ? ['month' => 'short', 'year' => '2-digit'] : null">
                    <flux:chart.axis.tick />
                </flux:chart.axis>
                <flux:chart.axis :axis="$horizontal ? 'x' : 'y'">
                    <flux:chart.axis.grid />
                    <flux:chart.axis.tick />
                </flux:chart.axis>
            </flux:chart.svg>

            <flux:chart.tooltip>
                @if ($months)
                    <flux:chart.tooltip.heading field="month" :format="['month' => 'long', 'year' => 'numeric']" />
                @else
                    <flux:chart.tooltip.heading field="title" />
                @endif
                @foreach ($chart['series'] as $field => $series)
                    <flux:chart.tooltip.value :field="$field" :label="$series['label']">
                        <flux:chart.legend.indicator :class="$colors[$series['color']]['dot']" />
                    </flux:chart.tooltip.value>
                @endforeach
            </flux:chart.tooltip>
        </flux:chart>
    @endif
</flux:card>
