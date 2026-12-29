{{-- VDR > Candidates: everyone who can be applied for in a batch, or has been, same layout as the other list pages --}}
<div class="list-page">
    @php
        $editsVdr = auth()->user()->can('edit-module', 'vdr');
        $tradeNames = \App\Support\OptionLists::names('work-trades');
    @endphp

    <x-breadcrumbs :items="[
        ['label' => 'VDR'],
        ['label' => 'Candidates', 'href' => route('vdr.candidates.index')],
    ]" />

    <div class="list-header">
        <div>
            <flux:heading size="xl" level="1">Candidates</flux:heading>
            <flux:subheading>The workers who can be applied for in a VDR batch: a contractor's own candidates (OWN) and CLAB's (CLAB).</flux:subheading>
        </div>

        @if ($editsVdr)
            <div class="detail-actions">
                <flux:button :href="route('vdr.candidates.upload')" wire:navigate>Upload</flux:button>
                <flux:button variant="primary" :href="route('vdr.candidates.create')" wire:navigate>Add candidate</flux:button>
            </div>
        @endif
    </div>

    <div class="filter-area">
        <div class="list-filters">
            <flux:input
                wire:model.live.debounce.300ms="search"
                icon="search"
                placeholder="Search name, passport no. or reference no..."
                clearable
                class="list-search"
            />

            <flux:select wire:model.live="country" variant="listbox" placeholder="Any country" class="list-status" clearable>
                @foreach (\App\Models\VdrBiodata::COUNTRIES as $option)
                    <flux:select.option :value="$option">{{ $option }}</flux:select.option>
                @endforeach
            </flux:select>

            <flux:select wire:model.live="type" variant="listbox" placeholder="OWN and CLAB" class="list-status" clearable>
                @foreach (\App\Models\VdrBiodata::TYPES as $key => $label)
                    <flux:select.option :value="$key">{{ $label }}</flux:select.option>
                @endforeach
            </flux:select>

            <flux:select wire:model.live="state" variant="listbox" placeholder="In a batch or not" class="list-status" clearable>
                @foreach (\App\Models\VdrBiodata::STATES as $key => $label)
                    <flux:select.option :value="$key">{{ $label }} ({{ $this->stateCounts[$key] }})</flux:select.option>
                @endforeach
            </flux:select>

            <x-saved-views :views="$this->savedViews" :active="$this->activeViewId" :can-save="$this->hasFilters()" />

            @if ($this->hasFilters())
                <flux:button variant="filled" wire:click="clearFilters">Clear filters</flux:button>
            @endif
        </div>
    </div>

    <flux:card class="table-card">
        <flux:table :paginate="$this->candidates" bleed>
            <flux:table.columns>
                <flux:table.column sortable :sorted="$sortBy === 'name'" :direction="$sortDirection" wire:click="sort('name')">Candidate</flux:table.column>
                <flux:table.column sortable :sorted="$sortBy === 'passport_no'" :direction="$sortDirection" wire:click="sort('passport_no')">Passport no.</flux:table.column>
                <flux:table.column sortable :sorted="$sortBy === 'nationality'" :direction="$sortDirection" wire:click="sort('nationality')">Country</flux:table.column>
                <flux:table.column>Biodata</flux:table.column>
                <flux:table.column>Trade</flux:table.column>
                <flux:table.column>Recruiter</flux:table.column>
                <flux:table.column sortable :sorted="$sortBy === 'passport_expires_at'" :direction="$sortDirection" wire:click="sort('passport_expires_at')">Passport expiry</flux:table.column>
                <flux:table.column sortable :sorted="$sortBy === 'received_at'" :direction="$sortDirection" wire:click="sort('received_at')">Received</flux:table.column>
                <flux:table.column>Batch</flux:table.column>
                <flux:table.column sticky class="sticky-col"><span class="sr-only">Actions</span></flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($this->candidates as $candidate)
                    @php
                        $batch = $candidate->batchWorker?->batch;
                        $canEdit = $editsVdr && (! $batch || $batch->canChangeWorkers());
                    @endphp
                    <flux:table.row :key="'c-'.$candidate->id" class="hover-row">
                        <flux:table.cell class="cell-name">
                            <flux:text variant="strong">{{ $candidate->name }}</flux:text>
                            <flux:text size="sm" class="tabular">{{ $candidate->reference_no }}</flux:text>
                        </flux:table.cell>
                        <flux:table.cell>{{ $candidate->passport_no }}</flux:table.cell>
                        <flux:table.cell>{{ $candidate->nationality }}</flux:table.cell>
                        <flux:table.cell class="cell-name">
                            <flux:badge size="sm" :color="$candidate->type === 'own' ? 'blue' : 'teal'" :inset="$candidate->contractor ? null : 'top bottom'">{{ $candidate->typeLabel() }}</flux:badge>
                            @if ($candidate->contractor)
                                <flux:text size="sm">{{ $candidate->contractor->name }}</flux:text>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>{{ $tradeNames[$candidate->trade] ?? $candidate->trade ?? '—' }}</flux:table.cell>
                        <flux:table.cell>{{ $candidate->recruiter?->name ?? '—' }}</flux:table.cell>
                        <flux:table.cell>
                            @php $tone = \App\Models\Contractor::expiryTone($candidate->passport_expires_at); @endphp
                            <span @class(['expiry-'.$tone => $tone])>{{ $candidate->passport_expires_at?->format('d M Y') ?? '—' }}</span>
                        </flux:table.cell>
                        <flux:table.cell>{{ $candidate->received_at->format('d M Y') }}</flux:table.cell>
                        <flux:table.cell>
                            @if ($batch)
                                <flux:link :href="route('vdr.batches.show', $batch)" variant="ghost" wire:navigate>{{ $batch->batch_no }}</flux:link>
                                <flux:badge size="sm" :color="$batch->stageColor()" inset="top bottom">{{ $batch->stageLabel() }}</flux:badge>
                            @else
                                <flux:badge size="sm" color="green" inset="top bottom">Available</flux:badge>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell sticky align="end" class="sticky-col">
                            @if ($canEdit || $batch)
                                <flux:dropdown position="bottom" align="end">
                                    <flux:button variant="ghost" size="sm" icon="ellipsis" inset="top bottom" aria-label="Actions for {{ $candidate->name }}" />
                                    <flux:menu>
                                        @if ($canEdit)
                                            <flux:menu.item icon="pencil" :href="route('vdr.candidates.edit', $candidate)" wire:navigate>Edit</flux:menu.item>
                                        @endif
                                        @if ($batch)
                                            <flux:menu.item icon="eye" :href="route('vdr.batches.show', $batch)" wire:navigate>View batch</flux:menu.item>
                                        @elseif ($canEdit)
                                            <flux:menu.item icon="trash" variant="danger" wire:click="startDelete({{ $candidate->id }})">Delete</flux:menu.item>
                                        @endif
                                    </flux:menu>
                                </flux:dropdown>
                            @endif
                        </flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="10">
                            <div class="table-empty">
                                <flux:heading>No candidates found</flux:heading>
                                @if ($this->hasFilters())
                                    <flux:text>Try a different search or clear the filters.</flux:text>
                                    <flux:button size="sm" wire:click="clearFilters">Clear filters</flux:button>
                                @else
                                    <flux:text>Add the workers a contractor wants to bring in, then put them in a batch.</flux:text>
                                    @if ($editsVdr)
                                        <flux:button size="sm" :href="route('vdr.candidates.create')" wire:navigate>Add candidate</flux:button>
                                    @endif
                                @endif
                            </div>
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </flux:card>

    <flux:modal name="candidate-delete" class="save-view-modal">
        @if ($editsVdr && $deleting)
            <form wire:submit="delete" class="modal-form">
                <div>
                    <flux:heading size="lg">Delete {{ $deleting->name }}?</flux:heading>
                    <flux:text class="card-header-text">Their biodata ({{ $deleting->passport_no }}) is removed for good. They are in no batch.</flux:text>
                </div>

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="filled">Keep candidate</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="danger">Delete</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>

    <x-save-view-modal example="Bangladesh, available" />
</div>
