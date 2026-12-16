{{-- VDR > Batch > Add workers: more workers for a draft batch, from the biodata, within the quota --}}
<div class="list-page">
    @php
        $workorder = $batch->workorder;
        $backUrl = $this->batchUrl();
    @endphp

    @unless ($fullPage)
        <x-breadcrumbs :items="[
            ['label' => 'VDR'],
            ['label' => 'All VDRs', 'href' => route('vdr.workorders.index')],
            ['label' => 'Workorder details', 'href' => route('vdr.workorders.show', $workorder)],
            ['label' => 'Batch details', 'href' => $backUrl],
            ['label' => 'Add workers'],
        ]" />
    @endunless

    <div>
        <flux:heading size="xl" level="1">Add workers</flux:heading>
        <div class="identity-line">
            <flux:text variant="strong">Batch {{ $batch->batch_no }}</flux:text>
            <flux:text class="identity-sep" aria-hidden="true">·</flux:text>
            <flux:text variant="strong">{{ $workorder->workorder_no }}</flux:text>
            <flux:text class="identity-sep" aria-hidden="true">·</flux:text>
            <flux:text variant="strong">{{ $workorder->contractor->name }}</flux:text>
            <flux:badge size="sm" :color="$workorder->isOutsource() ? 'sky' : null">{{ $workorder->workerTypeLabel() }} workers</flux:badge>
        </div>
    </div>

    <form wire:submit="submit" class="application-form">
        <flux:card size="sm" class="table-card">
            @include('livewire.vdr.partials.biodata-picker', ['country' => $batch->country])
        </flux:card>

        <div class="settings-actions">
            <flux:button variant="ghost" :href="$backUrl" wire:navigate>Cancel</flux:button>
            <flux:button type="submit" variant="primary" icon="user-plus" :disabled="(bool) $workorder->quotaProblem()">
                Add workers{{ count($biodataIds) ? ' ('.count($biodataIds).')' : '' }}
            </flux:button>
        </div>
    </form>
</div>
