{{-- Local Transfer > Dashboard: one screen. The key figures, then workers moved each month, the workers held by CLAB
     and the outsource transfers due back to CLAB soonest. Everything links to the list, filtered. --}}
<div class="list-page">
    <x-breadcrumbs :items="[['label' => 'Local Transfer'], ['label' => 'Dashboard']]" />

    <div class="list-header">
        <div>
            <flux:heading size="xl" level="1">Local Transfer Dashboard</flux:heading>
            <flux:subheading>Workers moved between contractors at a glance, as of {{ today()->format('j F Y') }}.</flux:subheading>
        </div>

        <flux:button :href="route('local-transfers.index')" wire:navigate>All local transfers</flux:button>
    </div>

    @include('livewire.local-transfers.partials.stat-strip')

    <div class="dashboard-grid">
        <flux:card size="sm" class="flex flex-col gap-3">
            <div>
                <flux:heading>Workers transferred</flux:heading>
                <flux:text class="card-header-text">Each month, the last 12 months.</flux:text>
            </div>

            <flux:chart :value="$this->monthlyWorkers" class="min-h-48 flex-1">
                <flux:chart.svg>
                    <flux:chart.bar field="workers" class="text-accent" />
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
                    <flux:chart.tooltip.value field="normal" label="Normal" />
                    <flux:chart.tooltip.value field="outsource" label="Outsource" />
                </flux:chart.tooltip>
            </flux:chart>
        </flux:card>

        {{-- Workers returned to CLAB that no contractor has taken yet --}}
        @php $held = array_sum(array_column($this->heldByClab, 'count')); @endphp
        <flux:card size="sm" class="flex flex-col gap-3">
            <div class="card-header">
                <div>
                    <flux:heading>Held by CLAB</flux:heading>
                    <flux:text class="card-header-text">
                        {{ $held ? number_format($held).' '.str('worker')->plural($held) : 'Workers' }} returned to CLAB, waiting for a new contractor.
                    </flux:text>
                </div>
                @if ($held)
                    @can('module', 'labour')
                        <flux:button size="sm" variant="filled" :href="route('labour.workers', ['clab' => 1, 'status' => 'active'])" wire:navigate>View all</flux:button>
                    @endcan
                @endif
            </div>

            @if ($held)
                <x-breakdown :rows="$this->heldByClab" />
            @else
                <flux:text>CLAB holds no workers right now.</flux:text>
            @endif
        </flux:card>

        <flux:card size="sm" class="flex flex-col gap-3">
            <div class="card-header">
                <div>
                    <flux:heading>Due back to CLAB</flux:heading>
                    <flux:text class="card-header-text">Outsource contracts ending soonest.</flux:text>
                </div>
                @if ($this->dueBackCounts['total'])
                    <flux:button size="sm" variant="filled" :href="route('local-transfers.index', ['due_back' => 1])" wire:navigate>View all</flux:button>
                @endif
            </div>

            <div class="due-list">
                @forelse ($this->dueBackSoonest as $transfer)
                    <a href="{{ route('local-transfers.show', $transfer) }}" wire:navigate class="due-row">
                        <div class="due-row-text">
                            <flux:text variant="strong" class="truncate">{{ $transfer->toContractor->name }}</flux:text>
                            <flux:text size="sm">{{ $transfer->reference_no }} · {{ $transfer->workers_count }} {{ str('worker')->plural($transfer->workers_count) }}</flux:text>
                        </div>
                        <x-expiry-date :date="$transfer->contract_ends_at" :prefix="false" />
                    </a>
                @empty
                    <flux:text>No outsource workers due back in the next 60 days.</flux:text>
                @endforelse
            </div>
        </flux:card>
    </div>
</div>
