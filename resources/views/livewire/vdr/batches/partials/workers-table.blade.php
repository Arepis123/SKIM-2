{{-- A VDR batch's workers, and what has happened to each: the Workers tab of the batch (on the batch page or the whole
     batch in its own tab) and the list of its workers in its own browser tab ($workersOnly = true there: no row actions,
     no Open in new tab). Searched, sorted and exported as on a contractor's Workers tab (ListsVdrBatchWorkers). From the
     batch page: $editable, whether staff may take a worker out of the draft; then what can be said or undone of their
     arrival. --}}
@php
    $workersOnly ??= false;
    $editable ??= false;
    $all = $batch->workers;
    // Not here yet: they can be said not to have turned up (PTM). Handed over, that no PLKS will come. Those, a visa and an arrival can be undone for a while
    $edits = ! $workersOnly && auth()->user()->can('edit-module', 'vdr');
    $awaited = $edits && $batch->canRecordPtm() ? $batch->toArrive()->modelKeys() : [];
    $plksAwaited = $edits ? $batch->plksWaiting()->modelKeys() : [];
    $visasToUndo = fn ($worker) => $edits ? array_filter(\App\Models\VdrBatch::VISAS, fn (string $kind) => $batch->canUndoVisa($worker, $kind), ARRAY_FILTER_USE_KEY) : [];
    $hasActions = ! $workersOnly && ($editable || $awaited || $plksAwaited || ($edits && $all->contains(fn ($worker) => $batch->canUndoPtm($worker) || $batch->canUndoNoPlks($worker) || $batch->canUndoArrival($worker) || $visasToUndo($worker))));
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
                        <p>No PLKS: left before their work permit was issued, so the batch does not wait for it. The place stays used.</p>
                    @endif
                </x-info>
            </div>
        </div>

        <div class="flex items-center gap-2">
            <div class="w-64">
                <flux:input size="sm" icon="search" placeholder="Search workers" wire:model.live.debounce.300ms="workerSearch" clearable />
            </div>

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

    <flux:table bleed container:class="directors-table" class="table-compact">
        <flux:table.columns>
            <flux:table.column align="end">No.</flux:table.column>
            <flux:table.column sortable :sorted="$workerSort === 'name'" :direction="$workerSortDirection" wire:click="sortWorkers('name')">Worker</flux:table.column>
            <flux:table.column sortable :sorted="$workerSort === 'passport_no'" :direction="$workerSortDirection" wire:click="sortWorkers('passport_no')">Passport no.</flux:table.column>
            <flux:table.column sortable :sorted="$workerSort === 'standing'" :direction="$workerSortDirection" wire:click="sortWorkers('standing')">Status</flux:table.column>
            <flux:table.column sortable :sorted="$workerSort === 'biodata_type'" :direction="$workerSortDirection" wire:click="sortWorkers('biodata_type')">Biodata</flux:table.column>
            <flux:table.column sortable :sorted="$workerSort === 'recruiter'" :direction="$workerSortDirection" wire:click="sortWorkers('recruiter')">Recruiter</flux:table.column>
            <flux:table.column sortable :sorted="$workerSort === 'fwcms_ref'" :direction="$workerSortDirection" wire:click="sortWorkers('fwcms_ref')">FWCMS ref.</flux:table.column>
            <flux:table.column sortable :sorted="$workerSort === 'quota_approval_no'" :direction="$workerSortDirection" wire:click="sortWorkers('quota_approval_no')">Quota approval no.</flux:table.column>
            <flux:table.column sortable :sorted="$workerSort === 'cv_receipt_no'" :direction="$workerSortDirection" wire:click="sortWorkers('cv_receipt_no')">CV receipt</flux:table.column>
            <flux:table.column sortable :sorted="$workerSort === 'cv_printed_at'" :direction="$workerSortDirection" wire:click="sortWorkers('cv_printed_at')">CV printed</flux:table.column>
            <flux:table.column sortable :sorted="$workerSort === 'evisa'" :direction="$workerSortDirection" wire:click="sortWorkers('evisa')">eVisa</flux:table.column>
            <flux:table.column sortable :sorted="$workerSort === 'entry_date'" :direction="$workerSortDirection" wire:click="sortWorkers('entry_date')">Entry date</flux:table.column>
            <flux:table.column sortable :sorted="$workerSort === 'handed_over_at'" :direction="$workerSortDirection" wire:click="sortWorkers('handed_over_at')">Handed over</flux:table.column>
            <flux:table.column sortable :sorted="$workerSort === 'plks_printed_at'" :direction="$workerSortDirection" wire:click="sortWorkers('plks_printed_at')">PLKS printed</flux:table.column>
            @if ($hasActions)
                <flux:table.column><span class="sr-only">Actions</span></flux:table.column>
            @endif
        </flux:table.columns>

        <flux:table.rows>
            @forelse ($shown as $worker)
                <flux:table.row :key="'w-'.$worker->id" class="hover-row">
                    <flux:table.cell align="end" class="tabular">{{ $loop->iteration }}</flux:table.cell>
                    <flux:table.cell variant="strong">
                        @if ($worker->labourWorker)
                            <flux:link :href="route('labour.workers.show', $worker->labourWorker)" wire:navigate>{{ $worker->name }}</flux:link>
                        @else
                            {{ $worker->name }}
                        @endif
                    </flux:table.cell>
                    <flux:table.cell>{{ $worker->passport_no }}</flux:table.cell>
                    <flux:table.cell>
                        @if ($standing = $worker->standing($batch))
                            <flux:badge size="sm" :color="$standing['color']" inset="top bottom">{{ $standing['label'] }}</flux:badge>
                        @else
                            —
                        @endif
                    </flux:table.cell>
                    <flux:table.cell>
                        <flux:badge size="sm" :color="$worker->biodata_type === 'own' ? 'blue' : 'teal'" inset="top bottom">{{ $worker->biodataTypeLabel() }}</flux:badge>
                    </flux:table.cell>
                    <flux:table.cell>{{ $worker->recruiter?->name ?? '—' }}</flux:table.cell>
                    <flux:table.cell>{{ $worker->fwcms_ref ?? '—' }}</flux:table.cell>
                    <flux:table.cell>{{ $worker->quota_approval_no ?? '—' }}</flux:table.cell>
                    <flux:table.cell>{{ $worker->cv_receipt_no ?? '—' }}</flux:table.cell>
                    <flux:table.cell>{{ $worker->cv_printed_at?->format('d M Y') ?? '—' }}</flux:table.cell>
                    <flux:table.cell>
                        @if ($worker->evisa_printed_at)
                            Printed {{ $worker->evisa_printed_at->format('d M Y') }}
                        @elseif ($worker->evisa_submitted_at)
                            Submitted {{ $worker->evisa_submitted_at->format('d M Y') }}
                        @else
                            —
                        @endif
                    </flux:table.cell>
                    <flux:table.cell>{{ $worker->entry_date?->format('d M Y') ?? '—' }}</flux:table.cell>
                    <flux:table.cell>{{ $worker->handed_over_at?->format('d M Y') ?? '—' }}</flux:table.cell>
                    <flux:table.cell>
                        @if ($worker->no_plks_at)
                            None, {{ $worker->no_plks_at->format('d M Y') }}
                            <x-info about="why {{ $worker->name }} gets no PLKS">{{ $worker->no_plks_reason }}</x-info>
                        @else
                            {{ $worker->plks_printed_at?->format('d M Y') ?? '—' }}
                        @endif
                    </flux:table.cell>
                    @if ($hasActions)
                        @php
                            $canPtm = in_array($worker->id, $awaited, true);
                            $canUndoPtm = $edits && $batch->canUndoPtm($worker);
                            $canUndoArrival = $edits && $batch->canUndoArrival($worker);
                            $canNoPlks = in_array($worker->id, $plksAwaited, true);
                            $canUndoNoPlks = $edits && $batch->canUndoNoPlks($worker);
                            $undoVisas = $visasToUndo($worker);
                        @endphp
                        <flux:table.cell align="end">
                            @if ($editable || $canPtm || $undoVisas || $canUndoPtm || $canUndoArrival || $canNoPlks || $canUndoNoPlks)
                                <flux:dropdown position="bottom" align="end">
                                    <flux:button variant="ghost" size="sm" icon="ellipsis" inset="top bottom" aria-label="Actions for {{ $worker->name }}" />
                                    <flux:menu>
                                        @if ($editable)
                                            <flux:menu.item icon="user-minus" variant="danger" wire:click="confirmRemove({{ $worker->id }})">Take out of the batch</flux:menu.item>
                                        @endif
                                        @if ($canPtm)
                                            <flux:menu.item icon="user-x" wire:click="startPtm({{ $worker->id }})">Did not turn up (PTM)</flux:menu.item>
                                        @endif
                                        @foreach ($undoVisas as $kind => $visa)
                                            <flux:menu.item icon="undo-2" wire:click="undoVisa({{ $worker->id }}, '{{ $kind }}')">Undo {{ $visa['name'] }}</flux:menu.item>
                                        @endforeach
                                        @if ($canUndoPtm)
                                            <flux:menu.item icon="undo-2" wire:click="undoPtm({{ $worker->id }})">Undo PTM</flux:menu.item>
                                        @endif
                                        @if ($canUndoArrival)
                                            <flux:menu.item icon="undo-2" wire:click="undoArrival({{ $worker->id }})">{{ $worker->hasContract() ? 'Undo arrival and contract' : 'Undo arrival' }}</flux:menu.item>
                                        @endif
                                        @if ($canNoPlks)
                                            <flux:menu.item icon="user-x" wire:click="startNoPlks({{ $worker->id }})">No PLKS will come</flux:menu.item>
                                        @endif
                                        @if ($canUndoNoPlks)
                                            <flux:menu.item icon="undo-2" wire:click="undoNoPlks({{ $worker->id }})">Undo no PLKS</flux:menu.item>
                                        @endif
                                    </flux:menu>
                                </flux:dropdown>
                            @endif
                        </flux:table.cell>
                    @endif
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell :colspan="$hasActions ? 15 : 14">
                        <div class="table-empty">
                            @if ($searching)
                                <flux:heading>No workers match "{{ trim($workerSearch) }}"</flux:heading>
                                <flux:text>Try another name, passport no., recruiter, FWCMS ref., quota approval no. or CV receipt.</flux:text>
                            @else
                                <flux:heading>No workers in this batch</flux:heading>
                                <flux:text>{{ $editable ? 'Add workers from the biodata to apply for them.' : 'The workers in this batch will appear here.' }}</flux:text>
                            @endif
                        </div>
                    </flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>
</flux:card>
