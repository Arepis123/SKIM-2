{{-- The table of livewire.vdr.batches.partials.workers-table, with what it has worked out: a row a worker, with a tick box where Bulk Edit is allowed --}}
<flux:table bleed container:class="directors-table" class="table-compact">
    <flux:table.columns>
        @if ($corrects)
            <flux:table.column class="check-col">
                @if ($shown->isNotEmpty())
                    <flux:checkbox.all aria-label="Tick all workers" />
                @endif
            </flux:table.column>
        @endif
        <flux:table.column align="end">No.</flux:table.column>
        <flux:table.column sortable :sorted="$workerSort === 'name'" :direction="$workerSortDirection" wire:click="sortWorkers('name')">Worker</flux:table.column>
        <flux:table.column sortable :sorted="$workerSort === 'passport_no'" :direction="$workerSortDirection" wire:click="sortWorkers('passport_no')">Passport no.</flux:table.column>
        <flux:table.column sortable :sorted="$workerSort === 'standing'" :direction="$workerSortDirection" wire:click="sortWorkers('standing')">Status</flux:table.column>
        <flux:table.column sortable :sorted="$workerSort === 'biodata_type'" :direction="$workerSortDirection" wire:click="sortWorkers('biodata_type')">Biodata type</flux:table.column>
        <flux:table.column sortable :sorted="$workerSort === 'recruiter'" :direction="$workerSortDirection" wire:click="sortWorkers('recruiter')">Recruiter</flux:table.column>
        <flux:table.column sortable :sorted="$workerSort === 'fwcms_ref'" :direction="$workerSortDirection" wire:click="sortWorkers('fwcms_ref')">FWCMS ref.</flux:table.column>
        <flux:table.column sortable :sorted="$workerSort === 'quota_approval_no'" :direction="$workerSortDirection" wire:click="sortWorkers('quota_approval_no')">Quota approval no.</flux:table.column>
        <flux:table.column sortable :sorted="$workerSort === 'cv_receipt_no'" :direction="$workerSortDirection" wire:click="sortWorkers('cv_receipt_no')">CV receipt</flux:table.column>
        <flux:table.column sortable :sorted="$workerSort === 'cv_printed_at'" :direction="$workerSortDirection" wire:click="sortWorkers('cv_printed_at')">CV printed</flux:table.column>
        <flux:table.column sortable :sorted="$workerSort === 'evisa'" :direction="$workerSortDirection" wire:click="sortWorkers('evisa')">eVisa</flux:table.column>
        <flux:table.column sortable :sorted="$workerSort === 'entry_date'" :direction="$workerSortDirection" wire:click="sortWorkers('entry_date')">Entry date</flux:table.column>
        <flux:table.column sortable :sorted="$workerSort === 'handed_over_at'" :direction="$workerSortDirection" wire:click="sortWorkers('handed_over_at')">Handed over</flux:table.column>
        <flux:table.column sortable :sorted="$workerSort === 'jim_submitted_at'" :direction="$workerSortDirection" wire:click="sortWorkers('jim_submitted_at')">Submitted to JIM</flux:table.column>
        <flux:table.column sortable :sorted="$workerSort === 'plks_printed_at'" :direction="$workerSortDirection" wire:click="sortWorkers('plks_printed_at')">Received from JIM</flux:table.column>
        <flux:table.column sortable :sorted="$workerSort === 'green_card_processed_at'" :direction="$workerSortDirection" wire:click="sortWorkers('green_card_processed_at')">Green card processed</flux:table.column>
        <flux:table.column sortable :sorted="$workerSort === 'green_card_received_at'" :direction="$workerSortDirection" wire:click="sortWorkers('green_card_received_at')">Green card received</flux:table.column>
        <flux:table.column sortable :sorted="$workerSort === 'proforma_invoice'" :direction="$workerSortDirection" wire:click="sortWorkers('proforma_invoice')">Proforma invoice</flux:table.column>
        @if ($hasActions)
            <flux:table.column><span class="sr-only">Actions</span></flux:table.column>
        @endif
    </flux:table.columns>

    <flux:table.rows>
        @forelse ($shown as $worker)
            <flux:table.row :key="'w-'.$worker->id" class="hover-row">
                @if ($corrects)
                    <flux:table.cell class="check-col">
                        <flux:checkbox :value="(string) $worker->id" :aria-label="'Tick '.$worker->name" />
                    </flux:table.cell>
                @endif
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
                        @php $payment = $batch->isWithFwcms() ? $worker->paymentStanding() : null; @endphp
                        <flux:badge size="sm" :color="$standing['color']" :inset="$payment ? null : 'top bottom'">{{ $standing['label'] }}</flux:badge>
                        @if ($payment)
                            <flux:text size="sm">{{ $payment }}</flux:text>
                        @endif
                    @else
                        —
                    @endif
                </flux:table.cell>
                <flux:table.cell>
                    <flux:badge size="sm" :color="$worker->biodataTypeColor()" inset="top bottom">{{ $worker->biodataTypeLabel() }}</flux:badge>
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
                <flux:table.cell>{{ $worker->jim_submitted_at?->format('d M Y') ?? '—' }}</flux:table.cell>
                <flux:table.cell>
                    @if ($worker->no_plks_at)
                        None, {{ $worker->no_plks_at->format('d M Y') }}
                        <x-info about="why {{ $worker->name }} gets no PLKS">{{ $worker->no_plks_reason }}</x-info>
                    @else
                        {{ $worker->plks_printed_at?->format('d M Y') ?? '—' }}
                    @endif
                </flux:table.cell>
                <flux:table.cell>{{ $worker->green_card_processed_at?->format('d M Y') ?? '—' }}</flux:table.cell>
                <flux:table.cell>
                    @if ($worker->no_green_card_at)
                        None, {{ $worker->no_green_card_at->format('d M Y') }}
                        <x-info about="why {{ $worker->name }} gets no green card">{{ $worker->no_green_card_reason }}</x-info>
                    @else
                        {{ $worker->green_card_received_at?->format('d M Y') ?? '—' }}
                    @endif
                </flux:table.cell>
                <flux:table.cell>{{ $worker->proforma_invoice ?? '—' }}</flux:table.cell>
                @if ($hasActions)
                    @php
                        $canPtm = in_array($worker->id, $awaited, true);
                        $canUndoPtm = $edits && $batch->canUndoPtm($worker);
                        $canUndoArrival = $edits && $batch->canUndoArrival($worker);
                        $canNone = array_filter($papers, fn (string $paper) => in_array($worker->id, $noneAwaited[$paper], true), ARRAY_FILTER_USE_KEY);
                        $undoNones = $noneToUndo($worker);
                        $undoVisas = $visasToUndo($worker);
                    @endphp
                    <flux:table.cell align="end">
                        @if ($editable || $corrects || $canPtm || $undoVisas || $canUndoPtm || $canUndoArrival || $canNone || $undoNones)
                            <flux:dropdown position="bottom" align="end">
                                <flux:button variant="ghost" size="sm" icon="ellipsis" inset="top bottom" aria-label="Actions for {{ $worker->name }}" />
                                <flux:menu>
                                    @if ($editable)
                                        <flux:menu.item icon="pencil" :href="route('vdr.batches.edit-worker', ['batch' => $batch, 'worker' => $worker, ...$fromHere])" wire:navigate>Edit details</flux:menu.item>
                                        <flux:menu.item icon="user-minus" variant="danger" wire:click="confirmRemove({{ $worker->id }})">Take out of the batch</flux:menu.item>
                                    @endif
                                    @if ($corrects)
                                        <flux:menu.item icon="pencil" wire:click="startCorrect({{ $worker->id }})">Edit</flux:menu.item>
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
                                    @foreach ($canNone as $paper => $none)
                                        <flux:menu.item icon="user-x" wire:click="startNone({{ $worker->id }}, '{{ $paper }}')">No {{ $none['name'] }} will come</flux:menu.item>
                                    @endforeach
                                    @foreach ($undoNones as $paper => $none)
                                        <flux:menu.item icon="undo-2" wire:click="undoNone({{ $worker->id }}, '{{ $paper }}')">Undo no {{ $none['name'] }}</flux:menu.item>
                                    @endforeach
                                </flux:menu>
                            </flux:dropdown>
                        @endif
                    </flux:table.cell>
                @endif
            </flux:table.row>
        @empty
            <flux:table.row>
                <flux:table.cell :colspan="18 + ($hasActions ? 1 : 0) + ($corrects ? 1 : 0)">
                    <div class="table-empty">
                        @if ($searching)
                            <flux:heading>No workers match "{{ trim($workerSearch) }}"</flux:heading>
                            <flux:text>Try another name, passport no., recruiter, FWCMS ref., quota approval no., CV receipt or proforma invoice.</flux:text>
                        @else
                            <flux:heading>No workers in this batch</flux:heading>
                            <flux:text>{{ $editable ? 'Add them one by one, or upload a file of them.' : 'The workers in this batch will appear here.' }}</flux:text>
                        @endif
                    </div>
                </flux:table.cell>
            </flux:table.row>
        @endforelse
    </flux:table.rows>
</flux:table>
