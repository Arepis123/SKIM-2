{{-- VDR > Dashboard: one screen. The key figures, then workers who arrived each month, batches at each stage, CLAB's
     quotas and the client quotas expiring soonest. Everything links to All VDRs or the Quota page, filtered. --}}
<div class="list-page">
    <x-breadcrumbs :items="[['label' => 'VDR'], ['label' => 'Dashboard']]" />

    <div class="list-header">
        <div>
            <flux:heading size="xl" level="1">VDR dashboard</flux:heading>
            <flux:subheading>New foreign workers brought in for contractors at a glance, as of {{ today()->format('j F Y') }}.</flux:subheading>
        </div>

        <flux:button icon="id-card-lanyard" :href="route('vdr.workorders.index')" wire:navigate>All VDRs</flux:button>
    </div>

    @include('livewire.vdr.partials.stat-strip')

    <div class="dashboard-grid dashboard-grid-2">
        <flux:card size="sm" class="flex flex-col gap-3">
            <div>
                <flux:heading>Workers arrived</flux:heading>
                <flux:text class="card-header-text">Each month, the last 12 months.</flux:text>
            </div>

            <flux:chart :value="$this->monthlyArrivals" class="min-h-48 flex-1">
                <flux:chart.svg>
                    <flux:chart.bar field="arrived" class="text-accent" />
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
                    <flux:chart.tooltip.value field="arrived" label="Arrived" />
                    <flux:chart.tooltip.value field="ptm" label="Did not turn up (PTM)" />
                </flux:chart.tooltip>
            </flux:chart>
        </flux:card>

        <flux:card size="sm" class="flex flex-col gap-3">
            <div>
                <flux:heading>Batches in progress</flux:heading>
                <flux:text class="card-header-text">At each stage.</flux:text>
            </div>

            <x-breakdown :rows="$this->stageRows" />
        </flux:card>

        <flux:card size="sm" class="flex flex-col gap-3">
            <div class="card-header">
                <div>
                    <flux:heading>CLAB quotas</flux:heading>
                    <flux:text class="card-header-text">Places left, expiring soonest first.</flux:text>
                </div>
                <flux:button size="sm" variant="ghost" :href="route('vdr.quotas.index')" wire:navigate>View all</flux:button>
            </div>

            <div class="due-list">
                @forelse ($this->clabQuotas as $quota)
                    <a href="{{ route('vdr.quotas.index', ['search' => $quota->approval_no]) }}" wire:navigate class="due-row">
                        <div class="due-row-text">
                            <flux:text variant="strong" class="truncate">{{ $quota->approval_no }}</flux:text>
                            <flux:text size="sm" class="truncate">{{ number_format($quota->balance()) }} of {{ number_format($quota->approved_count) }} left · {{ $quota->forWhom() }}</flux:text>
                        </div>
                        <x-expiry-date :date="$quota->expires_at" :prefix="false" />
                    </a>
                @empty
                    <flux:text>No valid CLAB quota has places left. Add one on the Quota page to submit batches to FWCMS.</flux:text>
                @endforelse
            </div>
        </flux:card>

        <flux:card size="sm" class="flex flex-col gap-3">
            <div class="card-header">
                <div>
                    <flux:heading>Client quotas expiring</flux:heading>
                    <flux:text class="card-header-text">Within {{ \App\Models\VdrQuota::EXPIRING_WITHIN }} days, places unused.</flux:text>
                </div>
                @if ($this->stats['expiring'])
                    <flux:button size="sm" variant="ghost" :href="route('vdr.workorders.index', ['quota' => 'expiring'])" wire:navigate>View all</flux:button>
                @endif
            </div>

            <div class="due-list">
                @forelse ($this->expiringWorkorders as $workorder)
                    <a href="{{ route('vdr.workorders.show', $workorder) }}" wire:navigate class="due-row">
                        <div class="due-row-text">
                            <flux:text variant="strong" class="truncate">{{ $workorder->contractor->name }}</flux:text>
                            <flux:text size="sm">{{ $workorder->workorder_no }} · {{ $workorder->quotaLeft() }} {{ str('place')->plural($workorder->quotaLeft()) }} left</flux:text>
                        </div>
                        <x-expiry-date :date="$workorder->quota->expires_at" :prefix="false" />
                    </a>
                @empty
                    <flux:text>No client quota expires in the next {{ \App\Models\VdrQuota::EXPIRING_WITHIN }} days with places unused.</flux:text>
                @endforelse
            </div>
        </flux:card>
    </div>
</div>
