{{-- The Finance key figures (ReceiptFigures), on All receipts and the dashboard. Each opens the list, filtered. --}}
@php
    $stats = $this->stats;
    $rm = fn (float $amount) => 'RM '.number_format($amount, 2);
    $count = fn (int $n) => number_format($n).' '.str('receipt')->plural($n);
    $day = today()->toDateString();
    $month = ['from' => today()->startOfMonth()->toDateString(), 'to' => today()->endOfMonth()->toDateString()];
@endphp
<flux:card class="stat-strip">
    <x-stat label="Received today" icon="banknote" color="teal" :value="$rm($stats['today']['total'])" :href="route('finance.receipts.index', ['status' => 'issued', 'from' => $day, 'to' => $day])">
        {{ $count($stats['today']['count']) }}
    </x-stat>

    <x-stat label="Received this month" icon="calendar" color="blue" :value="$rm($stats['month']['total'])" :href="route('finance.receipts.index', ['status' => 'issued'] + $month)">
        {{ $rm($stats['last_month']) }} last month
    </x-stat>

    <x-stat label="SST this month" icon="receipt-text" color="violet" :value="$rm($stats['sst'])">
        CLAB's own service tax
    </x-stat>

    <x-stat label="Cancelled this month" icon="undo-2" color="amber" :value="number_format($stats['cancelled'])" :href="route('finance.receipts.index', ['status' => 'cancelled'] + $month)">
        Not counted in the amounts
    </x-stat>
</flux:card>
