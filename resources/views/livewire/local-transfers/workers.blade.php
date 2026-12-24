{{-- Full-width worker list of a local transfer in its own browser tab --}}
<div class="flex flex-col gap-4">
    <div class="flex items-start justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">Workers</flux:heading>
            <div class="identity-line">
                <flux:text variant="strong">{{ $transfer->reference_no }}</flux:text>
                <flux:text class="identity-sep" aria-hidden="true">·</flux:text>
                <flux:text>{{ $transfer->fromContractor->name }} → {{ $transfer->toContractor->name }}</flux:text>
                <flux:badge size="sm" :color="$transfer->stageColor()">{{ $transfer->stageLabel() }}</flux:badge>
            </div>
        </div>

        <flux:button size="sm" x-on:click="window.close()">Close</flux:button>
    </div>

    @include('livewire.local-transfers.partials.workers-table', ['standalone' => true])
</div>
