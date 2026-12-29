{{-- Under the heading of a page about one batch: its no., workorder and contractor. Needs $batch. --}}
<div class="identity-line">
    <flux:text variant="strong">Batch {{ $batch->batch_no }}</flux:text>
    <flux:text class="identity-sep" aria-hidden="true">·</flux:text>
    <flux:text variant="strong">{{ $batch->workorder->workorder_no }}</flux:text>
    <flux:text class="identity-sep" aria-hidden="true">·</flux:text>
    <flux:text variant="strong">{{ $batch->workorder->contractor->name }}</flux:text>
    <flux:badge size="sm" :color="$batch->workorder->isOutsource() ? 'sky' : null">{{ $batch->workorder->workerTypeLabel() }} workers</flux:badge>
</div>
