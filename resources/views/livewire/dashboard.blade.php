{{-- Management dashboard: workforce and the three worker operations (VDR, Renewal, Local Transfer) --}}
@php
    $headline = $this->headline;
    $pipelines = $this->pipelines;
    $range = \App\Livewire\Dashboard::RANGES[$this->range]['label'] ?? 'Last 30 days';
    // Literal Tailwind classes per operation colour (so Tailwind compiles them).
    $tones = [
        'teal' => ['bar' => 'bg-teal-500', 'line' => 'text-teal-500', 'dot' => 'bg-teal-500'],
        'blue' => ['bar' => 'bg-blue-500', 'line' => 'text-blue-500', 'dot' => 'bg-blue-500'],
        'amber' => ['bar' => 'bg-amber-500', 'line' => 'text-amber-500', 'dot' => 'bg-amber-500'],
    ];
    $dotColors = ['red' => 'bg-red-500', 'amber' => 'bg-amber-500', 'zinc' => 'bg-zinc-400'];
    // Legend dots matching Flux's doughnut slices (Dashboard::SLICE_COLORS).
    $sliceDots = ['teal' => 'bg-teal-500', 'blue' => 'bg-blue-500', 'violet' => 'bg-violet-500', 'amber' => 'bg-amber-500', 'rose' => 'bg-rose-500', 'cyan' => 'bg-cyan-500', 'indigo' => 'bg-indigo-500'];
@endphp

<div class="flex flex-col gap-6">
    @if (auth()->user()->usesBoxMenu())
        {{-- Management and Super Admin with the box menu: no sidebar, so the way back to Home --}}
        <x-breadcrumbs :items="[['label' => 'Dashboard']]" class="-mb-2" />
    @endif

    {{-- Heading and period --}}
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ $this->greeting() }}</flux:heading>
            <flux:text class="mt-1">CLAB's foreign construction workforce across Peninsular Malaysia, as of {{ today()->format('d M Y') }}.</flux:text>
        </div>

        <div class="w-44">
            <flux:select variant="listbox" size="sm" wire:model.live="range" aria-label="Period">
                @foreach (\App\Livewire\Dashboard::RANGES as $key => $option)
                    <flux:select.option :value="$key">{{ $option['label'] }}</flux:select.option>
                @endforeach
            </flux:select>
        </div>
    </div>

    {{-- Headline numbers --}}
    <flux:card class="stat-strip">
        <x-stat label="Foreign workers on record" icon="users" color="blue" :value="number_format($headline['workforce'])">
            With {{ number_format($headline['contractors']) }} active {{ Str::plural('contractor', $headline['contractors']) }}
        </x-stat>

        @foreach (['vdr' => ['id-card-lanyard', 'teal'], 'renewal' => ['repeat-2', 'violet'], 'transfer' => ['handshake', 'amber']] as $key => [$icon, $color])
            @php $stat = $headline[$key]; @endphp
            <x-stat :label="$stat['label']" :icon="$icon" :color="$color" :value="number_format($stat['value'])">
                {{ $this->changeText($stat['change']) ?? $range }}
            </x-stat>
        @endforeach
    </flux:card>

    {{-- Worker movement, last 12 months --}}
    <flux:card size="sm">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div>
                <flux:heading>Worker movement</flux:heading>
                <flux:text class="mt-1">Workers through each operation per month, {{ today()->startOfMonth()->subMonths(12)->format('M Y') }} to {{ today()->startOfMonth()->subMonth()->format('M Y') }}.</flux:text>
            </div>

            <div class="flex flex-wrap items-center gap-4">
                @foreach (\App\Livewire\Dashboard::OPERATIONS as $op)
                    <div class="flex items-center gap-2">
                        <div class="size-2.5 rounded-full {{ $tones[$op['color']]['dot'] }}"></div>
                        <flux:text size="sm">{{ $op['label'] }}</flux:text>
                    </div>
                @endforeach
            </div>
        </div>

        <flux:chart :value="$this->movement" class="mt-4 aspect-[3/1] min-h-56">
            <flux:chart.svg>
                @foreach (\App\Livewire\Dashboard::OPERATIONS as $key => $op)
                    <flux:chart.line :field="$key" :class="$tones[$op['color']]['line']" />
                    <flux:chart.point :field="$key" :class="$tones[$op['color']]['line']" />
                @endforeach
                <flux:chart.axis axis="x" field="month" :format="['month' => 'short']">
                    <flux:chart.axis.tick />
                    <flux:chart.axis.line />
                </flux:chart.axis>
                <flux:chart.axis axis="y">
                    <flux:chart.axis.grid />
                    <flux:chart.axis.tick />
                </flux:chart.axis>
                <flux:chart.cursor />
            </flux:chart.svg>

            <flux:chart.tooltip>
                <flux:chart.tooltip.heading field="month" :format="['month' => 'long', 'year' => 'numeric']" />
                @foreach (\App\Livewire\Dashboard::OPERATIONS as $key => $op)
                    <flux:chart.tooltip.value :field="$key" :label="$op['label']">
                        <flux:chart.legend.indicator :class="$tones[$op['color']]['dot']" />
                    </flux:chart.tooltip.value>
                @endforeach
            </flux:chart.tooltip>
        </flux:chart>
    </flux:card>

    {{-- Work in progress per operation --}}
    <div class="grid gap-4 lg:grid-cols-3">
        @foreach ($pipelines as $key => $op)
            @php $widest = max(1, max(array_column($op['stages'], 'applications'))); @endphp
            <flux:card size="sm" class="flex flex-col gap-4">
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <flux:heading>{{ $op['label'] }}</flux:heading>
                        <flux:text class="mt-1">
                            {{ number_format($op['open']) }} open {{ Str::plural('application', $op['open']) }}, {{ number_format($op['open_workers']) }} {{ Str::plural('worker', $op['open_workers']) }}
                        </flux:text>
                    </div>
                    <div class="stat-icon stat-icon-{{ $op['color'] }}">
                        <flux:icon :name="$op['icon']" />
                    </div>
                </div>

                {{-- Open applications by stage --}}
                <div class="flex flex-col gap-3">
                    @foreach ($op['stages'] as $stage)
                        <div>
                            <div class="flex items-baseline justify-between gap-3">
                                <flux:text>{{ $stage['label'] }}</flux:text>
                                <flux:text variant="strong" class="tabular">{{ $stage['applications'] }}</flux:text>
                            </div>
                            <div class="mt-1.5 h-1.5 rounded-full bg-zinc-100 dark:bg-white/10">
                                <div class="h-full rounded-full {{ $tones[$op['color']]['bar'] }}" style="width: {{ round($stage['applications'] / $widest * 100) }}%"></div>
                            </div>
                        </div>
                    @endforeach
                </div>

                {{-- Pinned to the bottom so the three cards line up --}}
                <div class="mt-auto flex flex-col gap-4">
                    <flux:separator variant="subtle" />

                    <div class="grid grid-cols-3 gap-4">
                        <div>
                            <flux:text>Avg. time</flux:text>
                            <flux:heading>{{ $op['turnaround'] !== null ? $op['turnaround'].' days' : '—' }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>Over {{ $op['overdue_after'] }} days</flux:text>
                            <flux:heading @class(['expiry-expired' => $op['overdue']])>{{ $op['overdue'] }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>Oldest open</flux:text>
                            <flux:heading>{{ $op['oldest'] !== null ? $op['oldest'].' days' : '—' }}</flux:heading>
                        </div>
                </div>
                </div>
            </flux:card>
        @endforeach
    </div>

    <div class="grid gap-4 lg:grid-cols-3">
        {{-- Needs attention --}}
        <flux:card size="sm">
            <flux:heading>Needs attention</flux:heading>
            <flux:text class="mt-1">Workers and contractors that need action now.</flux:text>

            <div class="mt-4 flex flex-col">
                @foreach ($this->attention as $item)
                    <div class="flex items-center justify-between gap-3 border-t border-zinc-100 py-2.5 first:border-t-0 dark:border-white/10">
                        <div class="flex min-w-0 items-center gap-2.5">
                            <div class="size-2 shrink-0 rounded-full {{ $item['count'] ? $dotColors[$item['color']] : 'bg-zinc-200 dark:bg-white/15' }}"></div>
                            <flux:text>{{ $item['label'] }}</flux:text>
                        </div>
                        <flux:text :variant="$item['count'] ? 'strong' : null" class="tabular">{{ number_format($item['count']) }}</flux:text>
                    </div>
                @endforeach
            </div>
        </flux:card>

        {{-- Workforce by nationality and by state: doughnuts with the total in the middle --}}
        @foreach ([['Workers by nationality', 'Active foreign workers by country of origin.', $this->nationalities], ['Workers by state', "Active workers by their contractor's HQ state.", $this->states]] as [$title, $text, $rows])
            <flux:card size="sm">
                <flux:heading>{{ $title }}</flux:heading>
                <flux:text class="mt-1">{{ $text }}</flux:text>

                <div class="mt-4 flex items-center gap-5">
                    <div class="relative size-36 shrink-0">
                        <flux:chart :value="$rows" class="size-full">
                            <flux:chart.svg gutter="0">
                                <flux:chart.pie field="total" label-field="label" inner-radius="64%" />
                            </flux:chart.svg>

                            <flux:chart.tooltip>
                                <flux:chart.tooltip.heading field="label" />
                                <flux:chart.tooltip.value field="total" label="Workers">
                                    <flux:chart.tooltip.indicator />
                                </flux:chart.tooltip.value>
                            </flux:chart.tooltip>
                        </flux:chart>

                        <div class="pointer-events-none absolute inset-0 flex flex-col items-center justify-center">
                            <flux:heading size="lg" class="tabular">{{ number_format(array_sum(array_column($rows, 'total'))) }}</flux:heading>
                            <flux:text size="sm">workers</flux:text>
                        </div>
                    </div>

                    <div class="flex min-w-0 flex-1 flex-col gap-2">
                        @foreach ($rows as $row)
                            <div class="flex items-center justify-between gap-3">
                                <div class="flex min-w-0 items-center gap-2">
                                    <div class="size-2.5 shrink-0 rounded-full {{ $sliceDots[$row['color']] }}"></div>
                                    <flux:text class="truncate">{{ $row['label'] }}</flux:text>
                                </div>
                                <flux:text class="tabular shrink-0">{{ $row['share'] }}%</flux:text>
                            </div>
                        @endforeach
                    </div>
                </div>
            </flux:card>
        @endforeach
    </div>

    {{-- Largest contractors --}}
    <flux:card size="sm" class="table-card">
        <div>
            <flux:heading>Largest contractors</flux:heading>
            <flux:text class="card-header-text">By active foreign workers on record.</flux:text>
        </div>

        <flux:table bleed container:class="directors-table" class="table-compact">
            <flux:table.columns>
                <flux:table.column>CLAB ID</flux:table.column>
                <flux:table.column>Company name</flux:table.column>
                <flux:table.column>State</flux:table.column>
                <flux:table.column>CIDB grade</flux:table.column>
                <flux:table.column align="end">Active workers</flux:table.column>
                <flux:table.column>Status</flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @foreach ($this->topContractors as $contractor)
                    <flux:table.row :key="'top-'.$contractor->id" class="hover-row">
                        <flux:table.cell>{{ $contractor->clab_id }}</flux:table.cell>
                        <flux:table.cell variant="strong">
                            {{-- A link for those who open Contractor --}}
                            @if (auth()->user()->canOpen('contractor'))
                                <flux:link :href="route('contractors.show', $contractor)" wire:navigate variant="ghost">{{ $contractor->name }}</flux:link>
                            @else
                                {{ $contractor->name }}
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>{{ $contractor->state }}</flux:table.cell>
                        <flux:table.cell>{{ $contractor->cidb_grade }}</flux:table.cell>
                        <flux:table.cell align="end" class="tabular">{{ number_format($contractor->active_workers) }}</flux:table.cell>
                        <flux:table.cell>
                            <flux:badge size="sm" :color="$contractor->statusColor()" inset="top bottom">{{ $contractor->statusLabel() }}</flux:badge>
                        </flux:table.cell>
                    </flux:table.row>
                @endforeach
            </flux:table.rows>
        </flux:table>
    </flux:card>
</div>
