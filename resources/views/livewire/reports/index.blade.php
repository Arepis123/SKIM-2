{{-- Report: the reports of the modules the user opens across the top, laid out as Configuration: a search of every
     report over it, the modules on the left, the reports of the one picked on the right, by code (or what the search
     found, from every module). The report picked below, a page at a time, as the report viewer the user showed. Its
     toolbar: full screen and hide the list, then filters, print and export for Excel. Reports:
     App\Support\Reports\Report. Picking a module, searching, hiding the list and full screen:
     resources/js/report-viewer.js --}}
@php
    // What the search looks in: each report's code, name, description and module
    $searchTexts = [];
    foreach ($modules as $key => $reports) {
        foreach ($reports as $item) {
            $searchTexts[$item::KEY] = $item::CODE.' '.$item::NAME.' '.$item::DESCRIPTION.' '.\App\Models\User::MODULES[$key];
        }
    }
@endphp
<div class="list-page" x-data="reportViewer(@js($current), @js($searchTexts))">
    @php
        $keepTab = $tab === 'charts' ? ['tab' => 'charts'] : []; // the next report opens on the same tab
    @endphp

    <div class="list-header">
        <div>
            <flux:heading size="xl" level="1">Report</flux:heading>
            <flux:subheading>Reports from the modules you open. Pick one to see it, print it or export it for Excel.</flux:subheading>
        </div>
    </div>

    <div @class(['report-layout', 'has-report' => $definition]) x-bind:class="{ 'is-list-hidden': listHidden }">
        {{-- One card: the search of every report on top; the modules on the left; the reports of the one picked on the
             right, or what the search found. Picked and searched in the browser, so the report below stays open; ignored
             when the report updates, so the pick and the search stay --}}
        @if ($modules)
            <flux:card class="report-picker" wire:ignore>
                <div class="report-search">
                    <flux:input x-model="search" x-on:keydown.escape="search = ''" icon="magnifying-glass" clearable size="sm"
                        placeholder="Search reports by code or name" aria-label="Search every report by code, name or module" />
                </div>

                <nav class="report-nav" aria-label="Modules">
                    <flux:heading size="lg" class="report-nav-heading">Modules</flux:heading>

                    <flux:navlist>
                        @foreach (array_keys($modules) as $key)
                            <flux:navlist.item :current="$key === $current" wire:key="module-{{ $key }}"
                                x-on:click="pick({{ \Illuminate\Support\Js::from($key) }})" x-bind:data-current="! searching && module === {{ \Illuminate\Support\Js::from($key) }}" x-bind:aria-current="! searching && module === {{ \Illuminate\Support\Js::from($key) }}">
                                {{ \App\Models\User::MODULES[$key] }}
                            </flux:navlist.item>
                        @endforeach
                    </flux:navlist>
                </nav>

                @foreach ($modules as $key => $reports)
                    @php
                        $moduleLabel = \App\Models\User::MODULES[$key];
                    @endphp

                    <div class="report-module" wire:key="module-reports-{{ $key }}" x-show="! searching && module === @js($key)" @style(['display: none' => $key !== $current])>                    
                        <div class="report-list-table">
                            <div class="report-list-head" aria-hidden="true"><span>Code</span><span>Report</span></div>

                            <nav class="report-list-items" aria-label="{{ $moduleLabel }} reports">
                                @foreach ($reports as $item)
                                    @include('livewire.reports.partials.list-item')
                                @endforeach
                            </nav>
                        </div>
                    </div>
                @endforeach

                {{-- What the search found, from every module --}}
                <div class="report-module" x-show="searching" x-cloak>
                    <div class="report-list-bar">
                        <flux:heading size="lg">Search results</flux:heading>
                        <flux:text class="report-list-count" x-text="foundInWords"></flux:text>
                    </div>

                    <div class="report-list-table">
                        <div class="report-list-head report-list-wide" aria-hidden="true"><span>Code</span><span>Report</span><span class="report-list-module">Module</span></div>

                        <nav class="report-list-items" aria-label="Search results">
                            @foreach ($modules as $key => $reports)
                                @foreach ($reports as $item)
                                    @include('livewire.reports.partials.list-item', ['withModule' => true])
                                @endforeach
                            @endforeach

                            <flux:text class="report-list-none" x-show="found === 0">No reports match.</flux:text>
                        </nav>
                    </div>
                </div>
            </flux:card>
        @else
            <flux:card class="report-list">
                <div class="table-empty">
                    <flux:heading>No reports for you yet</flux:heading>
                    <flux:text>Each report belongs to a module. You see those of the modules you open.</flux:text>
                </div>
            </flux:card>
        @endif

        {{-- The report picked, on a sheet, under the list: full screen shows this frame alone --}}
        <div class="report-frame" x-ref="frame">
            @if ($definition)
                @php
                    $columns = $definition->columns();
                    $summary = $definition->summary();
                @endphp

                <div class="report-sheet" x-data="{ filtersOpen: false }">
                    <div class="report-toolbar">
                        <div class="report-tools">
                            <flux:button :href="route('reports.index', ['module' => $current] + $keepTab)" wire:navigate variant="ghost" size="sm" icon="arrow-left" class="report-back" aria-label="All reports" />

                            <flux:tooltip content="Full screen" x-show="! fullscreen">
                                <flux:button variant="ghost" size="sm" icon="maximize" x-on:click="toggleFullscreen" aria-label="Full screen" />
                            </flux:tooltip>
                            <flux:tooltip content="Leave full screen" x-show="fullscreen" x-cloak>
                                <flux:button variant="ghost" size="sm" icon="minimize" x-on:click="toggleFullscreen" aria-label="Leave full screen" />
                            </flux:tooltip>

                            <flux:tooltip content="Hide the list" class="report-list-toggle" x-show="! listHidden && ! fullscreen">
                                <flux:button variant="ghost" size="sm" icon="panel-top" x-on:click="listHidden = true" aria-label="Hide the list" />
                            </flux:tooltip>
                            <flux:tooltip content="Show the list" class="report-list-toggle" x-show="listHidden && ! fullscreen" x-cloak>
                                <flux:button variant="ghost" size="sm" icon="panel-top" x-on:click="listHidden = false" aria-label="Show the list" />
                            </flux:tooltip>
                        </div>

                        <div class="report-heading">
                            <flux:heading size="xl" level="2">{{ $definition::NAME }}</flux:heading>
                            <flux:text class="report-shown-for">Data shown for: <strong>{{ $definition->shownForHtml() }}</strong></flux:text>
                        </div>

                        <div class="report-tools report-tools-end">
                            <flux:tooltip content="Filters">
                                <flux:button variant="ghost" size="sm" icon="list-filter" x-on:click="filtersOpen = ! filtersOpen" x-bind:aria-expanded="filtersOpen" aria-label="Filters" />
                            </flux:tooltip>
                            <flux:tooltip content="Print">
                                <flux:button variant="ghost" size="sm" icon="printer" :href="$this->printUrl()" target="_blank" aria-label="Print" />
                            </flux:tooltip>
                            <flux:tooltip content="Export for Excel">
                                <flux:button variant="ghost" size="sm" icon="download" wire:click="export" aria-label="Export for Excel" />
                            </flux:tooltip>
                        </div>
                    </div>

                    {{-- The same report as charts, or as rows: Visualisation first, as in the sample --}}
                    <flux:tabs wire:model.live="tab" class="report-tabs">
                        <flux:tab name="charts">Visualisation</flux:tab>
                        <flux:tab name="table">Report</flux:tab>
                    </flux:tabs>

                    {{-- Filters: each report's own (Report::fields) --}}
                    <div class="report-filters" x-show="filtersOpen" x-cloak>
                        @foreach ($definition->fields() as $key => $field)
                            <div @class(['report-filter-range' => $field['type'] === 'range']) wire:key="filter-{{ $report }}-{{ $key }}">
                                @if ($field['type'] === 'range')
                                    <flux:date-picker wire:model.live="filters.{{ $key }}" mode="range" size="sm" :presets="$field['presets'] ?? 'thisMonth lastMonth last30Days yearToDate allTime'" with-presets
                                        :label="$field['label']" placeholder="Any time" clearable :max="today()->toDateString()" />
                                @elseif ($field['type'] === 'multiple')
                                    <flux:select wire:model.live="filters.{{ $key }}" variant="listbox" multiple searchable clearable size="sm" :label="$field['label']" :placeholder="$field['placeholder']">
                                        @foreach ($field['options'] as $value => $label)
                                            <flux:select.option :value="(string) $value" wire:key="filter-{{ $key }}-{{ $value }}">{{ $label }}</flux:select.option>
                                        @endforeach
                                    </flux:select>
                                @else
                                    <flux:select wire:model.live="filters.{{ $key }}" variant="listbox" size="sm" :label="$field['label']">
                                        @foreach ($field['options'] as $value => $label)
                                            <flux:select.option :value="(string) $value" wire:key="filter-{{ $key }}-{{ $value }}">{{ $label }}</flux:select.option>
                                        @endforeach
                                    </flux:select>
                                @endif
                            </div>
                        @endforeach
                    </div>

                    {{-- Figures for every row, not just this page --}}
                    @if ($summary)
                        <dl class="report-summary">
                            @foreach ($summary as $figure)
                                <div wire:key="figure-{{ $loop->index }}">
                                    <dt>{{ $figure['label'] }}</dt>
                                    <dd @class(['tabular', 'expiry-'.($figure['tone'] ?? '') => ($figure['tone'] ?? null) && $figure['value']])>
                                        {{ is_int($figure['value']) ? number_format($figure['value']) : $figure['value'] }}
                                    </dd>
                                </div>
                            @endforeach
                        </dl>
                    @endif

                    @if ($charts !== null)
                        <div @class(['report-charts', 'report-charts-pair' => count($charts) > 1]) wire:loading.class="is-loading">
                            @forelse ($charts as $chart)
                                @include('livewire.reports.partials.chart')
                            @empty
                                <div class="table-empty">
                                    <flux:heading>No charts for this report</flux:heading>
                                    <flux:text>Its rows are on the Report tab.</flux:text>
                                </div>
                            @endforelse
                        </div>
                    @else
                        <div class="report-table" wire:loading.class="is-loading">
                            <flux:table :paginate="$rows">
                                <flux:table.columns sticky>
                                    <flux:table.column align="end" class="report-no">No.</flux:table.column>
                                    @foreach ($columns as $column)
                                        <flux:table.column :align="$column['align'] ?? 'start'">{{ $column['label'] }}</flux:table.column>
                                    @endforeach
                                </flux:table.columns>

                                <flux:table.rows>
                                    @forelse ($rows as $row)
                                        <flux:table.row wire:key="row-{{ $rows->firstItem() + $loop->index }}">
                                            <flux:table.cell align="end" class="report-no tabular">{{ number_format($rows->firstItem() + $loop->index) }}</flux:table.cell>
                                            @foreach ($definition->cells($row) as $cell)
                                                <flux:table.cell :align="$columns[$loop->index]['align'] ?? 'start'">
                                                    @include('livewire.reports.partials.cell')
                                                </flux:table.cell>
                                            @endforeach
                                        </flux:table.row>
                                    @empty
                                        <flux:table.row>
                                            <flux:table.cell :colspan="count($columns) + 1">
                                                <div class="table-empty">
                                                    <flux:heading>Nothing to show</flux:heading>
                                                    <flux:text>No rows for these filters.</flux:text>
                                                </div>
                                            </flux:table.cell>
                                        </flux:table.row>
                                    @endforelse
                                </flux:table.rows>
                            </flux:table>
                        </div>
                    @endif

                    <div class="report-foot">
                        <flux:text>Report code: <strong>{{ $definition::CODE }}</strong></flux:text>
                        <flux:text>Data as at: <strong>{{ now()->format('d M Y, g:i a') }}</strong></flux:text>
                    </div>
                </div>
            @else
                <div class="report-sheet report-sheet-empty">
                    <div class="empty-state">
                        <flux:icon name="file-text" class="empty-state-icon" />
                        <flux:heading>{{ $modules ? 'Pick a report' : 'No report to show' }}</flux:heading>
                        <flux:text>{{ $modules ? 'Choose one from the list to see it here.' : 'Reports come with the modules you open in SKIM.' }}</flux:text>
                    </div>
                </div>
            @endif
        </div>
    </div>
</div>
