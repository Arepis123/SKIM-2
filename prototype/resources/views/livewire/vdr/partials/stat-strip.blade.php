{{-- The VDR key figures (VdrFigures), on All VDRs and the VDR dashboard. Each opens All VDRs, filtered. --}}
@php $stats = $this->stats; @endphp
<flux:card class="stat-strip">
    <x-stat label="Quota places left" icon="ticket" color="teal" :value="number_format($stats['placesLeft'])" :href="route('vdr.workorders.index', ['quota' => 'open'])">
        In {{ $stats['openWorkorders'] }} {{ str('workorder')->plural($stats['openWorkorders']) }} with a valid quota
    </x-stat>

    <x-stat label="Applied for this month" icon="user-plus" color="blue" :value="number_format($stats['appliedThisMonth'])">
        {{ str('worker')->plural($stats['appliedThisMonth']) }} in {{ $stats['batchesThisMonth'] }} {{ str('batch')->plural($stats['batchesThisMonth']) }}
    </x-stat>

    <x-stat label="Batches in progress" icon="layers" color="violet" :value="number_format($stats['inProgress'])">
        {{ $stats['drafts'] }} still {{ str('draft')->plural($stats['drafts']) }}
    </x-stat>

    <x-stat label="Quotas expiring" icon="calendar-clock" color="amber" :value="number_format($stats['expiring'])" :href="route('vdr.workorders.index', ['quota' => 'expiring'])"
        :tone="$stats['expiring'] ? 'soon' : null">
        Within {{ \App\Models\VdrQuota::EXPIRING_WITHIN }} days, places unused
    </x-stat>
</flux:card>
