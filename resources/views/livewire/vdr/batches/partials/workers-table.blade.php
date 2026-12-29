{{-- A VDR batch's workers, and what has happened to each: the Workers tab of the batch (on the batch page or the whole
     batch in its own tab) and the list of its workers in its own browser tab ($workersOnly = true there: no row actions,
     no Open in new tab). Searched, sorted and exported as on a contractor's Workers tab (ListsVdrBatchWorkers). From the
     batch page: $editable, whether staff may take a worker out of the draft; then what can be said or undone of their
     arrival, and Bulk Edit for those ticked, to put right what was recorded wrong. --}}
@php
    $workersOnly ??= false;
    $editable ??= false;
    $all = $batch->workers;
    // Not here yet: they can be said not to have turned up (PTM). Handed over, that no PLKS or green card will come. Those, a visa and an arrival can be undone for a while
    $edits = ! $workersOnly && auth()->user()->can('edit-module', 'vdr');
    $awaited = $edits && $batch->canRecordPtm() ? $batch->toArrive()->modelKeys() : [];
    $papers = \App\Models\VdrBatchWorker::NONE_TO_COME;
    $noneAwaited = array_map(fn (string $paper) => $edits ? $batch->canGetNone($paper)->modelKeys() : [], array_combine(array_keys($papers), array_keys($papers)));
    $noneToUndo = fn ($worker) => $edits ? array_filter($papers, fn (string $paper) => $batch->canUndoNone($worker, $paper), ARRAY_FILTER_USE_KEY) : [];
    $visasToUndo = fn ($worker) => $edits ? array_filter(\App\Models\VdrBatch::VISAS, fn (string $kind) => $batch->canUndoVisa($worker, $kind), ARRAY_FILTER_USE_KEY) : [];
    $corrects = $edits && $batch->canCorrect();
    $hasActions = ! $workersOnly && ($editable || $corrects || $awaited || array_filter($noneAwaited) || ($edits && $all->contains(fn ($worker) => $batch->canUndoPtm($worker) || $noneToUndo($worker) || $batch->canUndoArrival($worker) || $visasToUndo($worker))));
    $shown = $this->shownWorkers();
    $searching = trim($workerSearch) !== '';
@endphp

<flux:card size="sm" class="table-card">
    <div class="card-header">
        <div>
            <flux:heading>Workers</flux:heading>
            <div class="card-header-text">
                <flux:text inline>
                    {{ $all->count() }} {{ str('worker')->plural($all->count()) }} from {{ $batch->country }}.
                    @if ($searching)
                        Showing {{ $shown->count() }} matching "{{ trim($workerSearch) }}".
                    @endif
                </flux:text>
                <x-info about="the workers">
                    <p>PTM (Pekerja Tidak Masuk): did not turn up. The place stays used.</p>
                    @if ($batch->handed_over_at)
                        <p>Workers handed over link to their record in Labour.</p>
                        <p>JIM: Immigration. A worker's PLKS (work permit) is what is received from JIM.</p>
                        <p>No PLKS or no green card: left before it was received, so the batch does not wait for it. The place stays used.</p>
                    @endif
                </x-info>
            </div>
        </div>

        <div class="flex items-center gap-2">
            <div class="w-64">
                <flux:input size="sm" icon="search" placeholder="Search workers" wire:model.live.debounce.300ms="workerSearch" clearable />
            </div>

            @if ($corrects)
                <flux:button variant="filled" size="sm" wire:click="startCorrect" :disabled="! $tickedIds">Bulk Edit{{ $tickedIds ? ' ('.count($tickedIds).')' : '' }}</flux:button>
            @endif

            <flux:dropdown position="bottom" align="end">
                <flux:button icon:trailing="chevron-down" variant="primary" size="sm">Actions</flux:button>
                <flux:menu>
                    <flux:menu.item icon="download" wire:click="exportWorkers">Export</flux:menu.item>
                    @if (! $workersOnly)
                        <flux:menu.item icon="external-link" :href="route('vdr.batches.workers', $batch)" target="_blank">Open in new tab</flux:menu.item>
                    @endif
                </flux:menu>
            </flux:dropdown>
        </div>
    </div>

    @if ($corrects)
        {{-- Ticked for Bulk Edit --}}
        <flux:checkbox.group wire:model.live="tickedIds">
            @include('livewire.vdr.batches.partials.workers-rows')
        </flux:checkbox.group>
    @else
        @include('livewire.vdr.batches.partials.workers-rows')
    @endif
</flux:card>
