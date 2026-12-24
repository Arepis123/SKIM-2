{{-- The workers of a VDR batch, full width in their own browser tab --}}
<div class="flex flex-col gap-4">
    <div class="flex items-start justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">Workers</flux:heading>
            <div class="identity-line">
                <flux:text variant="strong">Batch {{ $batch->batch_no }}</flux:text>
                <flux:text class="identity-sep" aria-hidden="true">·</flux:text>
                <flux:text>{{ $batch->workorder->workorder_no }}</flux:text>
                <flux:text class="identity-sep" aria-hidden="true">·</flux:text>
                <flux:text>{{ $batch->workorder->contractor->name }}</flux:text>
                <flux:badge size="sm" :color="$batch->stageColor()">{{ $batch->stageLabel() }}</flux:badge>
            </div>
        </div>

        <flux:button size="sm" x-on:click="window.close()">Close</flux:button>
    </div>

    @include('livewire.vdr.batches.partials.workers-table', ['workersOnly' => true])
</div>
