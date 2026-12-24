{{-- Finance > Dashboard: one screen. The key figures, then what was received each month, and what the last 30 days'
     receipts were for and whom their fees are paid to. The figures and types link to the list, filtered. --}}
<div class="list-page">
    <x-breadcrumbs :items="[['label' => 'Finance'], ['label' => 'Dashboard']]" />

    <div class="list-header">
        <div>
            <flux:heading size="xl" level="1">Finance Dashboard</flux:heading>
            <flux:subheading>Payments received at a glance, as of {{ today()->format('j F Y') }}.</flux:subheading>
        </div>

        <flux:button :href="route('finance.receipts.index')" wire:navigate>All receipts</flux:button>
    </div>

    @include('livewire.finance.partials.stat-strip')

    <div class="dashboard-grid">
        <flux:card size="sm" class="flex flex-col gap-3">
            <div>
                <flux:heading>Received</flux:heading>
                <flux:text class="card-header-text">Each month in RM, the last 12 months.</flux:text>
            </div>

            <flux:chart :value="$this->monthlyTotals" class="min-h-48 flex-1">
                <flux:chart.svg>
                    <flux:chart.bar field="total" class="text-accent" />
                    <flux:chart.axis axis="x" field="month" :format="['month' => 'short']">
                        <flux:chart.axis.tick />
                    </flux:chart.axis>
                    <flux:chart.axis axis="y" :format="['notation' => 'compact']">
                        <flux:chart.axis.grid />
                        <flux:chart.axis.tick />
                    </flux:chart.axis>
                </flux:chart.svg>

                <flux:chart.tooltip>
                    <flux:chart.tooltip.heading field="month" :format="['month' => 'long', 'year' => 'numeric']" />
                    <flux:chart.tooltip.value field="total" label="Received (RM)" :format="['minimumFractionDigits' => 2]" />
                    <flux:chart.tooltip.value field="receipts" label="Receipts" />
                </flux:chart.tooltip>
            </flux:chart>
        </flux:card>

        <flux:card size="sm" class="flex flex-col gap-3">
            <div>
                <flux:heading>By payment type</flux:heading>
                <flux:text class="card-header-text">The last {{ $this::DAYS }} days.</flux:text>
            </div>

            @if ($this->byType)
                <x-breakdown :rows="$this->byType" />
            @else
                <flux:text>No receipts in the last {{ $this::DAYS }} days.</flux:text>
            @endif
        </flux:card>

        <flux:card size="sm" class="flex flex-col gap-3">
            <div>
                <flux:heading>Paid to</flux:heading>
                <flux:text class="card-header-text">Whom the fees are for, with SST, the last {{ $this::DAYS }} days.</flux:text>
            </div>

            @if ($this->byPayee)
                <x-breakdown :rows="$this->byPayee" />
            @else
                <flux:text>No receipts in the last {{ $this::DAYS }} days.</flux:text>
            @endif
        </flux:card>
    </div>
</div>
