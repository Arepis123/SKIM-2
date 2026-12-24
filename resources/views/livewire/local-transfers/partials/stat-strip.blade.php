{{-- The Local Transfer key figures (LocalTransferFigures), on All local transfers and the dashboard. Each opens the list, filtered. --}}
@php
    $stats = $this->stats;
    $count = fn (int $n, string $word) => number_format($n).' '.str($word)->plural($n);
@endphp
<flux:card class="stat-strip">
    <x-stat label="Pending approval" icon="clock" color="amber" :value="$stats['requested']['count']" :href="route('local-transfers.index', ['status' => 'requested'])">
        {{ $count($stats['requested']['workers'], 'worker') }}{{ $stats['draft'] ? ' · '.$count($stats['draft'], 'draft').' to send again' : '' }}
    </x-stat>

    <x-stat label="Pending handover" icon="clipboard-check" color="teal" :value="$stats['approved']['count']" :href="route('local-transfers.index', ['status' => 'approved'])">
        {{ $count($stats['approved']['workers'], 'worker') }}
    </x-stat>

    <x-stat label="Workers transferred" icon="handshake" color="blue" :value="number_format($stats['moved'])" :href="route('local-transfers.index', ['status' => 'completed', 'sortBy' => 'completed_at'])">
        Last 30 days, in {{ $count($stats['moved_transfers'], 'transfer') }}
    </x-stat>

    <x-stat label="Open over {{ \App\Models\LocalTransfer::OVERDUE_AFTER }} days" icon="triangle-exclamation-point" color="violet" :value="$stats['overdue']" :href="route('local-transfers.index', ['overdue' => 1])">
        {{ $stats['turnaround'] !== null ? 'Usually done in '.$count($stats['turnaround'], 'day') : 'Pending approval or handover' }}
    </x-stat>
</flux:card>
