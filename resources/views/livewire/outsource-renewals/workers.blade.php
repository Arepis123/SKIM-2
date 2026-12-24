{{-- Full-width worker list of an outsource renewal in its own browser tab --}}
<div class="flex flex-col gap-4">
    <div class="flex items-start justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">Workers</flux:heading>
            <div class="identity-line">
                <flux:text variant="strong">{{ $renewal->workorder_no }}</flux:text>
                <flux:text class="identity-sep" aria-hidden="true">·</flux:text>
                <flux:text>{{ $renewal->batchLabel() }}</flux:text>
                <flux:badge size="sm">{{ $renewal->nationality }}</flux:badge>
                <flux:badge size="sm" :color="$renewal->stageColor()">{{ $renewal->stageLabel() }}</flux:badge>
            </div>
        </div>

        <flux:button size="sm" x-on:click="window.close()">Close</flux:button>
    </div>

    @include('livewire.outsource-renewals.partials.workers-table', ['standalone' => true])
</div>
