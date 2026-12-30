{{-- Renewal > Dashboard, a tab each, starting with the workorders whose payment is still to be asked for. PLKS renewal:
     contractors with workers due and no FOMEMA request yet, workers due for counter renewal, renewals at each stage and
     those to follow up, how long this year's renewals took, applications each month by channel and Special Pass ones (as
     the legacy renewal dashboard had), and the contractors with the most workers due. Outsource renewal: its figures,
     permits ending each month and how far their workers are, where the workers stand from due to their new contract, those
     closest to their permit's end, renewals to follow up, and the arrival batches due --}}
@php
    // Literal Tailwind classes per series, so Tailwind compiles them. Each pair is checked for colour-blind separation and
    // contrast on the card, light and dark.
    $series = [
        'eclab' => ['label' => 'e-CLAB', 'line' => 'text-indigo-600 dark:text-indigo-400', 'dot' => 'bg-indigo-600 dark:bg-indigo-400'],
        'counter' => ['label' => 'Counter', 'line' => 'text-amber-600', 'dot' => 'bg-amber-600'],
        'special_pass' => ['label' => 'Applications', 'line' => 'text-orange-600 dark:text-orange-500', 'dot' => 'bg-orange-600 dark:bg-orange-500'],
        'special_pass_workers' => ['label' => 'Workers', 'line' => 'text-sky-600 dark:text-sky-500', 'dot' => 'bg-sky-600 dark:bg-sky-500'],
        // Outsource permits ending: stacked, not in a renewal at the base (amber, the ones to act on)
        'waiting' => ['label' => 'Not in a renewal', 'line' => 'text-amber-600', 'dot' => 'bg-amber-600'],
        'renewing' => ['label' => 'In a renewal', 'line' => 'text-indigo-600 dark:text-indigo-400', 'dot' => 'bg-indigo-600 dark:bg-indigo-400'],
        'renewed' => ['label' => 'Renewed', 'line' => 'text-teal-600 dark:text-teal-500', 'dot' => 'bg-teal-600 dark:bg-teal-500'],
    ];
    $months = $this->monthlyApplications;
    $period = \Illuminate\Support\Carbon::parse($months[0]['month'])->format('M Y').' to '.today()->format('M Y');
@endphp
<div class="list-page">
    <x-breadcrumbs :items="[['label' => 'Renewal'], ['label' => 'Dashboard']]" />

    <div class="list-header">
        <div>
            <flux:heading size="xl" level="1">Renewal Dashboard</flux:heading>
            <flux:subheading>
                {{ $tab === 'outsource' ? "CLAB's outsource workers, renewed an arrival batch at a time" : 'Normal workers, from e-CLAB and at the counter' }}, as of {{ today()->format('j F Y') }}.
            </flux:subheading>
        </div>

        {{-- The list and a new renewal of the tab shown --}}
        <div class="detail-actions">
            @if ($tab === 'outsource')
                <flux:button :href="route('outsource-renewals.index')" wire:navigate>Outsource renewal</flux:button>
                @can('edit-module', 'renewal')
                    <flux:button variant="primary" :href="route('outsource-renewals.create')" wire:navigate>New renewal</flux:button>
                @endcan
            @else
                <flux:button :href="route('renewals.index')" wire:navigate>PLKS renewal</flux:button>
                @can('edit-module', 'renewal')
                    <flux:button variant="primary" :href="route('renewals.create')" wire:navigate>New renewal</flux:button>
                @endcan
            @endif
        </div>
    </div>

    <flux:tab.group>
        <flux:tabs wire:model.live="tab" variant="segmented">
            <flux:tab name="plks">PLKS Renewal</flux:tab>
            <flux:tab name="outsource">Outsource Renewal</flux:tab>
        </flux:tabs>

        <flux:tab.panel name="plks" class="tab-panel">
            @php $stats = $this->stats; @endphp
            <flux:card class="stat-strip">
                <x-stat label="Due for counter renewal" icon="users" color="amber" :value="number_format($stats['due'])" :tone="$stats['expired'] ? 'expired' : null">
                    Not in a renewal{{ $stats['expired'] ? ' · '.number_format($stats['expired']).' expired' : ' yet' }}
                </x-stat>

                <x-stat label="In approval" icon="clipboard-check" color="violet" :value="$stats['in_approval']" :href="route('renewals.index', ['stage' => 'in_approval'])">
                    Renewals
                </x-stat>

                <x-stat label="With JIM" icon="send" color="blue" :value="$stats['with_jim']" :href="route('renewals.index', ['stage' => 'paid'])">
                    {{ $stats['to_be_paid'] ? $stats['to_be_paid'].' to pay Lanjutan · ' : '' }}{{ $stats['to_finish'] }} back from JIM{{ $stats['to_collect'] ? ' · '.$stats['to_collect'].' to collect' : '' }}
                </x-stat>

                <x-stat label="Permits renewed" icon="id-card" color="teal" :value="number_format($stats['renewed'])">
                    This month's JIM results
                </x-stat>
            </flux:card>

            <div class="dashboard-grid dashboard-grid-2">
                @include('livewire.renewals.partials.payments-to-request', ['kind' => 'plks', 'lists' => $this->paymentsToRequest('plks')])

                @include('livewire.renewals.partials.fomema-contractors')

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
        </flux:tab.panel>

        <flux:tab.panel name="outsource" class="tab-panel">
            @php $outsource = $this->outsourceStats; @endphp
            <flux:card class="stat-strip">
                <x-stat label="Due for renewal" icon="users" color="amber" :value="number_format($outsource['due'])" :tone="$outsource['expired'] ? 'expired' : null">
                    Not in a renewal{{ $outsource['expired'] ? ' · '.number_format($outsource['expired']).' expired' : ' yet' }}
                </x-stat>

                <x-stat label="In approval" icon="clipboard-check" color="violet" :value="$outsource['in_approval']" :href="route('outsource-renewals.index', ['stage' => 'in_approval'])">
                    Renewals
                </x-stat>

                <x-stat label="Payments not paid" icon="banknote" color="blue" :value="$outsource['payments']" :href="route('payment-requests.index', ['type' => 'outsource', 'status' => 'open'])">
                    {{ $outsource['payments'] ? 'RM '.number_format($outsource['payment_total']) : 'None waiting' }}{{ $outsource['to_pay'] ? ' · '.$outsource['to_pay'].' approved' : '' }}
                </x-stat>

                <x-stat label="Permits renewed" icon="id-card" color="teal" :value="number_format($outsource['renewed'])">
                    This month's ePass results
                </x-stat>
            </flux:card>

            <div class="dashboard-grid dashboard-grid-2">
                @include('livewire.renewals.partials.payments-to-request', ['kind' => 'outsource', 'lists' => $this->paymentsToRequest('outsource')])

                {{-- Stacked: how many permits end each month, and how far their workers are, so a month still to cover shows --}}
                @php
                    $permitMonths = $this->permitMonths;
                    $stack = ['waiting', 'renewing', 'renewed'];
                @endphp
                <flux:card size="sm" class="dashboard-span-2 flex flex-col gap-3">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <flux:heading>Permits ending each month</flux:heading>
                            <flux:text class="card-header-text">Outsource workers, by where they are. Ended: not renewed yet.</flux:text>
                        </div>

                        <div class="flex items-center gap-4">
                            @foreach ($stack as $field)
                                <div class="flex items-center gap-2">
                                    <div class="size-2.5 rounded-full {{ $series[$field]['dot'] }}"></div>
                                    <flux:text size="sm">{{ $series[$field]['label'] }}</flux:text>
                                </div>
                            @endforeach
                        </div>
                    </div>

                    <flux:chart :value="$permitMonths" class="min-h-56 flex-1">
                        <flux:chart.svg>
                            <flux:chart.stack width="40%" gap="2">
                                @foreach ($stack as $field)
                                    <flux:chart.bar :field="$field" :class="$series[$field]['line']" />
                                @endforeach
                            </flux:chart.stack>
                            <flux:chart.axis axis="x" field="label">
                                <flux:chart.axis.tick />
                            </flux:chart.axis>
                            <flux:chart.axis axis="y">
                                <flux:chart.axis.grid />
                                <flux:chart.axis.tick />
                            </flux:chart.axis>
                        </flux:chart.svg>

                        <flux:chart.tooltip>
                            <flux:chart.tooltip.heading field="title" />
                            @foreach ($stack as $field)
                                <flux:chart.tooltip.value :field="$field" :label="$series[$field]['label']">
                                    <flux:chart.legend.indicator :class="$series[$field]['dot']" />
                                </flux:chart.tooltip.value>
                            @endforeach
                        </flux:chart.tooltip>
                    </flux:chart>
                </flux:card>

                <flux:card size="sm" class="flex flex-col gap-3">
                    <div>
                        <flux:heading>Where the workers are</flux:heading>
                        <flux:text class="card-header-text">Each outsource worker, from due to their new contract.</flux:text>
                    </div>

                    <x-breakdown :rows="$this->journeyRows" />
                </flux:card>

                @php $atRisk = $this->atRiskWorkers; @endphp
                <flux:card size="sm" class="flex flex-col gap-3">
                    <div>
                        <flux:heading>Closest to their permit end</flux:heading>
                        <flux:text class="card-header-text">
                            Not renewed yet, permit ending within {{ \App\Models\OutsourceRenewal::AT_RISK_DAYS }} days or ended{{ $atRisk['total'] > $atRisk['workers']->count() ? ': the '.$atRisk['workers']->count().' soonest of '.number_format($atRisk['total']) : '' }}.
                        </flux:text>
                    </div>

                    <div class="due-list">
                        @forelse ($atRisk['workers'] as $worker)
                            {{-- Opens their renewal, or a new one for their batch; a plain row for those with Renewal view only --}}
                            <a @if ($worker['url']) href="{{ $worker['url'] }}" wire:navigate @endif class="due-row" wire:key="{{ $worker['key'] }}">
                                <div class="due-row-text">
                                    <flux:text variant="strong" class="truncate">{{ $worker['name'] }}</flux:text>
                                    <flux:text size="sm" class="truncate">{{ $worker['step'] }}{{ $worker['passport_no'] ? ' · '.$worker['passport_no'] : '' }}</flux:text>
                                </div>
                                <x-expiry-date :date="$worker['ends_on']" :prefix="false" />
                            </a>
                        @empty
                            <flux:text>No outsource worker's permit ends within {{ \App\Models\OutsourceRenewal::AT_RISK_DAYS }} days without being renewed.</flux:text>
                        @endforelse
                    </div>
                </flux:card>

                <flux:card size="sm" class="flex flex-col gap-3">
                    <div>
                        <flux:heading>To follow up</flux:heading>
                        <flux:text class="card-header-text">Renewals still being worked on that need a push.</flux:text>
                    </div>

                    <x-breakdown :rows="$this->outsourceFollowUpRows" />
                </flux:card>

                <flux:card size="sm" class="flex flex-col gap-3">
                    <div>
                        <flux:heading>Arrival batches due</flux:heading>
                        <flux:text class="card-header-text">Permits ending within {{ \App\Models\OutsourceRenewal::DUE_WITHIN_MONTHS }} months, workers not in a renewal yet.</flux:text>
                    </div>

                    <div class="due-list">
                        @forelse ($this->dueBatches as $batch)
                            {{-- Opens a new renewal for the batch; a plain row for those with Renewal view only --}}
                            <a @can('edit-module', 'renewal') href="{{ route('outsource-renewals.create', ['batch' => $batch['no']]) }}" wire:navigate @endcan class="due-row" wire:key="batch-{{ $batch['no'] }}">
                                <div class="due-row-text">
                                    <flux:text variant="strong" class="truncate">Batch {{ $batch['no'] }}</flux:text>
                                    <flux:text size="sm">{{ $batch['due'] }} {{ str('worker')->plural($batch['due']) }} due · entered {{ $batch['entered_on']->format('d M Y') }}</flux:text>
                                </div>
                                @if ($batch['ends_on'])
                                    <x-expiry-date :date="$batch['ends_on']" :prefix="false" />
                                @endif
                            </a>
                        @empty
                            <flux:text>No arrival batch has permits ending within {{ \App\Models\OutsourceRenewal::DUE_WITHIN_MONTHS }} months, outside a renewal.</flux:text>
                        @endforelse
                    </div>
                </flux:card>
            </div>
        </flux:tab.panel>
    </flux:tab.group>
</div>
