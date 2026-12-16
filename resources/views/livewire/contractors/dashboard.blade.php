{{-- Contractor > Dashboard: one screen, the figures on top and three cards of rows; everything links to the list, filtered --}}
@php
    $stats = $this->stats;
    $count = fn (int $n, string $word) => number_format($n).' '.str($word)->plural($n);
@endphp

<div class="list-page">
    <x-breadcrumbs :items="[['label' => 'Contractor'], ['label' => 'Dashboard']]" />

    <div class="list-header">
        <div>
            <flux:heading size="xl" level="1">Contractor dashboard</flux:heading>
            <flux:subheading>Registered contractors at a glance, as of {{ today()->format('j F Y') }}.</flux:subheading>
        </div>

        <flux:button icon="building" :href="route('contractors.index')" wire:navigate>All contractors</flux:button>
    </div>

    <flux:card class="stat-strip">
        <x-stat label="Active contractors" icon="building" color="teal" :value="number_format($stats['active'])" :href="route('contractors.index', ['status' => 'active'])">
            Of {{ $count($stats['total'], 'registered contractor') }}
        </x-stat>

        <x-stat label="Active workers" icon="users" color="blue" :value="number_format($stats['workers'])" :href="route('labour.workers', ['status' => 'active'])">
            With {{ $count($stats['employers'], 'contractor') }}
        </x-stat>

        <x-stat label="Suspended" icon="circle-x" color="amber" :value="number_format($stats['suspended'])" :href="route('contractors.index', ['status' => 'suspended'])">
            {{ number_format($stats['suspended_for_permits']) }} for expired worker permits
        </x-stat>

        <x-stat label="Expiring in 60 days" icon="triangle-exclamation-point" color="violet" :value="number_format($stats['expiring'])" :tone="$stats['expiring'] ? 'soon' : null" :href="route('contractors.index', ['expiring' => 1])">
            CLAB membership or CIDB
        </x-stat>
    </flux:card>

    <div class="dashboard-grid">
        <flux:card size="sm" class="flex flex-col gap-3">
            <flux:heading>Status</flux:heading>
            <div>
                <flux:text size="sm">Contractor status</flux:text>
                <x-breakdown :rows="$this->statusRows" />
            </div>
            <div>
                <flux:text size="sm">CLAB membership</flux:text>
                <x-breakdown :rows="$this->membershipRows" />
            </div>
            <div>
                <flux:text size="sm">CIDB membership</flux:text>
                <x-breakdown :rows="$this->cidbRows" />
            </div>
        </flux:card>

        <flux:card size="sm" class="flex flex-col gap-3">
            <div>
                <flux:heading>CIDB grade</flux:heading>
                <flux:text class="card-header-text">All registered contractors.</flux:text>
            </div>
            <x-breakdown :rows="$this->gradeRows" />
        </flux:card>

        <flux:card size="sm" class="flex flex-col gap-3">
            <div>
                <flux:heading>Largest contractors</flux:heading>
                <flux:text class="card-header-text">By active workers.</flux:text>
            </div>
            <x-breakdown :rows="$this->largestRows" />
        </flux:card>
    </div>
</div>
