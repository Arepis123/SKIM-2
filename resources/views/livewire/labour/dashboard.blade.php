{{-- Labour > Dashboard: one screen, the figures on top and three cards of rows; everything links to the list, filtered --}}
@php
    $stats = $this->stats;
    $count = fn (int $n, string $word) => number_format($n).' '.str($word)->plural($n);
@endphp

<div class="list-page">
    <x-breadcrumbs :items="[['label' => 'Labour'], ['label' => 'Dashboard']]" />

    <div class="list-header">
        <div>
            <flux:heading size="xl" level="1">Labour dashboard</flux:heading>
            <flux:subheading>Foreign workers at a glance, as of {{ today()->format('j F Y') }}.</flux:subheading>
        </div>

        <flux:button icon="users" :href="route('labour.workers')" wire:navigate>All labours</flux:button>
    </div>

    <flux:card class="stat-strip">
        <x-stat label="Active workers" icon="users" color="blue" :value="number_format($stats['active'])" :href="route('labour.workers', ['status' => 'active'])">
            {{ $count($stats['inactive'], 'inactive worker') }} on record
        </x-stat>

        <x-stat label="Added this month" icon="user-plus" color="teal" :value="number_format($stats['added'])" :href="route('labour.workers', ['added' => 1])">
            {{ number_format($stats['addedLastMonth']) }} in {{ today()->startOfMonth()->subMonth()->format('F') }}
        </x-stat>

        <x-stat label="Expiring in 60 days" icon="triangle-exclamation-point" color="violet" :value="number_format($stats['expiring'])" :tone="$stats['expiring'] ? 'soon' : null" :href="route('labour.workers', ['status' => 'active', 'expiring' => 1])">
            Work permit or passport
        </x-stat>

        <x-stat label="Not back from leave" icon="plane-landing" color="amber" :value="number_format($stats['notBack'])" :tone="$stats['notBack'] ? 'expired' : null" :href="route('labour.leave', ['status' => 'overdue'])">
            Past their return date
        </x-stat>
    </flux:card>

    <div class="dashboard-grid dashboard-grid-4">
        <flux:card size="sm" class="flex flex-col gap-3">
            <div>
                <flux:heading>Nationality</flux:heading>
                <flux:text class="card-header-text">Active workers.</flux:text>
            </div>
            <x-breakdown :rows="$this->nationalityRows" />
        </flux:card>

        <flux:card size="sm" class="flex flex-col gap-3">
            <div>
                <flux:heading>Type</flux:heading>
                <flux:text class="card-header-text">Active workers. Outsource: placed by CLAB.</flux:text>
            </div>
            <x-breakdown :rows="$this->typeRows" />
        </flux:card>

        <flux:card size="sm" class="flex flex-col gap-3">
            <div>
                <flux:heading>Passport expiry</flux:heading>
                <flux:text class="card-header-text">Active workers.</flux:text>
            </div>
            <x-breakdown :rows="$this->passportRows" />
        </flux:card>

        <flux:card size="sm" class="flex flex-col gap-3">
            <div>
                <flux:heading>Leave</flux:heading>
                <flux:text class="card-header-text">Applications still open.</flux:text>
            </div>
            <x-breakdown :rows="$this->leaveRows" />
        </flux:card>
    </div>
</div>
