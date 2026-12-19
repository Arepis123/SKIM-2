{{-- Renewal > Dashboard: workers due for counter renewal, renewals at each stage and those to follow up, how long this year's
     renewals took, applications each month by channel and Special Pass ones (as the legacy renewal dashboard had), and the
     contractors with the most workers due --}}
@php
    // Literal Tailwind classes per series, so Tailwind compiles them. Each pair is checked for colour-blind separation and
    // contrast on the card, light and dark.
    $series = [
        'eclab' => ['label' => 'e-CLAB', 'line' => 'text-indigo-600 dark:text-indigo-400', 'dot' => 'bg-indigo-600 dark:bg-indigo-400'],
        'counter' => ['label' => 'Counter', 'line' => 'text-amber-600', 'dot' => 'bg-amber-600'],
        'special_pass' => ['label' => 'Applications', 'line' => 'text-orange-600 dark:text-orange-500', 'dot' => 'bg-orange-600 dark:bg-orange-500'],
        'special_pass_workers' => ['label' => 'Workers', 'line' => 'text-sky-600 dark:text-sky-500', 'dot' => 'bg-sky-600 dark:bg-sky-500'],
    ];
    $months = $this->monthlyApplications;
    $period = \Illuminate\Support\Carbon::parse($months[0]['month'])->format('M Y').' to '.today()->format('M Y');
@endphp
<div class="list-page">
    <x-breadcrumbs :items="[['label' => 'Renewal'], ['label' => 'Dashboard']]" />

    <div class="list-header">
        <div>
            <flux:heading size="xl" level="1">Renewal dashboard</flux:heading>
            <flux:subheading>PLKS renewal, from e-CLAB and at the counter, at a glance, as of {{ today()->format('j F Y') }}.</flux:subheading>
        </div>

        <div class="detail-actions">
            <flux:button icon="repeat-2" :href="route('renewals.index')" wire:navigate>PLKS renewal</flux:button>
            @can('edit-module', 'renewal')
                <flux:button variant="primary" icon="plus" :href="route('renewals.create')" wire:navigate>New renewal</flux:button>
            @endcan
        </div>
    </div>

    @php $stats = $this->stats; @endphp
    <flux:card class="stat-strip">
        <x-stat label="Due for counter renewal" icon="users" color="amber" :value="number_format($stats['due'])" :tone="$stats['expired'] ? 'expired' : null">
            Normal workers, not in a renewal yet{{ $stats['expired'] ? ' · '.number_format($stats['expired']).' already expired' : '' }}
        </x-stat>

        <x-stat label="In approval" icon="clipboard-check" color="violet" :value="$stats['in_approval']" :href="route('renewals.index', ['stage' => 'in_approval'])">
            Renewals
        </x-stat>

        <x-stat label="With JIM" icon="send" color="blue" :value="$stats['with_jim']" :href="route('renewals.index', ['stage' => 'submitted'])">
            {{ $stats['to_finish'] }} back from JIM, to finish{{ $stats['to_collect'] ? ' · '.$stats['to_collect'].' to collect' : '' }}
        </x-stat>

        <x-stat label="Permits renewed" icon="id-card" color="teal" :value="number_format($stats['renewed'])">
            This month, as JIM's results came in
        </x-stat>
    </flux:card>

    <div class="dashboard-grid dashboard-grid-2">
        <flux:card size="sm" class="flex flex-col gap-3">
            <div>
                <flux:heading>Renewals in progress</flux:heading>
                <flux:text class="card-header-text">At each stage. Once approved, a renewal counts wherever its workers are.</flux:text>
            </div>

            <x-breakdown :rows="$this->stageRows" />
        </flux:card>

        <flux:card size="sm" class="flex flex-col gap-3">
            <div>
                <flux:heading>To follow up</flux:heading>
                <flux:text class="card-header-text">Renewals still being worked on that need a push.</flux:text>
            </div>

            <x-breakdown :rows="$this->followUpRows" />
        </flux:card>

        {{-- Two-series charts: grouped bars per month, a legend above, both counts in the tooltip --}}
        @foreach ([
            ['Applications received', 'Each month, '.$period.', by where they came from.', ['eclab', 'counter']],
            ['Special Pass renewals', 'Each month, '.$period.': applications, and the workers in them.', ['special_pass', 'special_pass_workers']],
        ] as [$title, $text, $fields])
            <flux:card size="sm" class="flex flex-col gap-3">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <flux:heading>{{ $title }}</flux:heading>
                        <flux:text class="card-header-text">{{ $text }}</flux:text>
                    </div>

                    <div class="flex items-center gap-4">
                        @foreach ($fields as $field)
                            <div class="flex items-center gap-2">
                                <div class="size-2.5 rounded-full {{ $series[$field]['dot'] }}"></div>
                                <flux:text size="sm">{{ $series[$field]['label'] }}</flux:text>
                            </div>
                        @endforeach
                    </div>
                </div>

                <flux:chart :value="$months" class="min-h-48 flex-1">
                    <flux:chart.svg>
                        <flux:chart.group>
                            @foreach ($fields as $field)
                                <flux:chart.bar :field="$field" :class="$series[$field]['line']" />
                            @endforeach
                        </flux:chart.group>
                        <flux:chart.axis axis="x" field="month" :format="['month' => 'short']">
                            <flux:chart.axis.tick />
                        </flux:chart.axis>
                        <flux:chart.axis axis="y">
                            <flux:chart.axis.grid />
                            <flux:chart.axis.tick />
                        </flux:chart.axis>
                    </flux:chart.svg>

                    <flux:chart.tooltip>
                        <flux:chart.tooltip.heading field="month" :format="['month' => 'long', 'year' => 'numeric']" />
                        @foreach ($fields as $field)
                            <flux:chart.tooltip.value :field="$field" :label="$series[$field]['label']">
                                <flux:chart.legend.indicator :class="$series[$field]['dot']" />
                            </flux:chart.tooltip.value>
                        @endforeach
                    </flux:chart.tooltip>
                </flux:chart>
            </flux:card>

            @if ($loop->first)
                <flux:card size="sm" class="flex flex-col gap-3">
                    <div>
                        <flux:heading>Time to complete</flux:heading>
                        <flux:text class="card-header-text">Renewals received in {{ today()->year }}, from the date submitted. Closed ones are left out.</flux:text>
                    </div>

                    <x-breakdown :rows="$this->turnaroundRows" />
                </flux:card>
            @endif
        @endforeach

        <flux:card size="sm" class="flex flex-col gap-3">
            <div>
                <flux:heading>Contractors with workers due</flux:heading>
                <flux:text class="card-header-text">Permits expired, or fewer than {{ \App\Models\PermitRenewal::COUNTER_WITHIN_DAYS }} days left: e-CLAB sends these to the counter.</flux:text>
            </div>

            <div class="due-list">
                @forelse ($this->dueContractors as $row)
                    {{-- Opens a new renewal for the contractor; a plain row for those with Renewal view only --}}
                    <a @can('edit-module', 'renewal') href="{{ route('renewals.create', ['contractor' => $row->contractor->id]) }}" wire:navigate @endcan class="due-row" wire:key="due-{{ $row->contractor->id }}">
                        <div class="due-row-text">
                            <flux:text variant="strong" class="truncate">{{ $row->contractor->name }}</flux:text>
                            <flux:text size="sm">{{ $row->due }} {{ str('worker')->plural($row->due) }} due{{ $row->expired ? ' · '.$row->expired.' expired' : '' }} · {{ $row->contractor->clab_id }}</flux:text>
                        </div>
                        <x-expiry-date :date="\Illuminate\Support\Carbon::parse($row->earliest)" :prefix="false" />
                    </a>
                @empty
                    <flux:text>No Normal worker's permit has expired or is within {{ \App\Models\PermitRenewal::COUNTER_WITHIN_DAYS }} days of expiry, outside a renewal.</flux:text>
                @endforelse
            </div>
        </flux:card>
    </div>
</div>
