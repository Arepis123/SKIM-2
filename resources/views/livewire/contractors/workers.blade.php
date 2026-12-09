{{-- Full-width worker list in its own browser tab --}}
<div class="flex flex-col gap-4">
    <div class="flex items-start justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">Workers</flux:heading>
            <div class="identity-line">
                <flux:text variant="strong">{{ $contractor->name }}</flux:text>
                <flux:text class="identity-sep" aria-hidden="true">·</flux:text>
                <flux:text>{{ $contractor->clab_id }}</flux:text>
                <flux:badge size="sm" :color="$contractor->statusColor()">{{ $contractor->statusLabel() }}</flux:badge>
            </div>
        </div>

        <flux:button size="sm" icon="x" x-on:click="window.close()">Close</flux:button>
    </div>

    @include('livewire.contractors.partials.workers-table', ['standalone' => true])
</div>
