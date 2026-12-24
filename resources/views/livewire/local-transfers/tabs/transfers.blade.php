{{-- The transfers table, under the All, Normal and Outsource tabs: one row per transfer, from one contractor to another.
     After Reference, the columns each user picked, in their order (Edit columns, in the gear menu): Type on the All tab only. --}}
<div class="filter-area">
    <div class="list-filters">
        <flux:input
            wire:model.live.debounce.300ms="search"
            icon="search"
            placeholder="Search reference, contractor name or CLAB ID..."
            clearable
            class="list-search"
        />

        <flux:select wire:model.live="status" variant="listbox" placeholder="All statuses" class="list-status" clearable>
            @foreach (\App\Models\LocalTransfer::STAGES as $key => $meta)
                <flux:select.option :value="$key">{{ $meta['label'] }} ({{ $this->statusCounts[$key] ?? 0 }})</flux:select.option>
            @endforeach
        </flux:select>

        <x-tag-filter />

        <flux:dropdown position="bottom" align="start">
            <flux:button>
                Filters
                @if ($this->advancedFilterCount())
                    <flux:badge size="sm" color="teal" class="filter-count">{{ $this->advancedFilterCount() }}</flux:badge>
                @endif
            </flux:button>

            <flux:popover class="filter-popover">
                <div class="filter-popover-body">
                    <flux:switch wire:model.live="overdue" label="Open over {{ \App\Models\LocalTransfer::OVERDUE_AFTER }} days" description="Pending approval or handover for too long." />

                    <flux:switch wire:model.live="dueBack" label="Due back to CLAB" description="Outsourced workers whose contract ends within 60 days or has ended." />
                </div>
            </flux:popover>
        </flux:dropdown>

        <x-saved-views :views="$this->savedViews" :active="$this->activeViewId" :can-save="$this->hasFilters()" />

        @if ($this->hasFilters())
            <flux:button variant="filled" wire:click="clearFilters">Clear filters</flux:button>
        @endif

        <x-remove-tag-button :$tag :total="$this->transfers->total()" />
    </div>

    @if ($chips = $this->activeChips())
        <div class="filter-chips">
            @foreach ($chips as $filter => $label)
                <flux:badge wire:key="chip-{{ $filter }}">
                    {{ $label }}
                    <flux:badge.close wire:click="removeFilter('{{ $filter }}')" aria-label="Remove filter {{ $label }}" />
                </flux:badge>
            @endforeach
        </div>
    @endif
</div>

<flux:card class="table-card">
    <flux:table :paginate="$this->transfers" bleed>
        <flux:table.columns>
            <flux:table.column sticky class="sticky-col" :sortable="true" :sorted="$sortBy === 'reference_no'" :direction="$sortDirection" wire:click="sort('reference_no')">Reference</flux:table.column>
            <x-list-headings :list="\App\Support\Lists\LocalTransferList::class" :columns="$this->shownColumns" :$sortBy :$sortDirection />
        </flux:table.columns>

        <flux:table.rows>
            @forelse ($this->transfers as $transfer)
                <flux:table.row :key="$transfer->id" class="hover-row">
                    <flux:table.cell sticky class="sticky-col">
                        <flux:link :href="route('local-transfers.show', $transfer)" variant="ghost" wire:navigate>{{ $transfer->reference_no }}</flux:link>
                        <x-tag-dots :tags="$this->myTags[$transfer->id] ?? null" />
                    </flux:table.cell>
                    @foreach ($this->shownColumns as $column)
                        @switch ($column)
                            @case ('from')
                                <flux:table.cell wire:key="{{ $transfer->id }}-{{ $column }}" variant="strong" class="cell-name">
                                    <flux:link :href="route('contractors.show', ['contractor' => $transfer->fromContractor, 'tab' => 'workers'])" variant="ghost" wire:navigate>{{ $transfer->fromContractor->name }}</flux:link>
                                </flux:table.cell>
                                @break
                            @case ('to')
                                <flux:table.cell wire:key="{{ $transfer->id }}-{{ $column }}" variant="strong" class="cell-name">
                                    <flux:link :href="route('contractors.show', ['contractor' => $transfer->toContractor, 'tab' => 'workers'])" variant="ghost" wire:navigate>{{ $transfer->toContractor->name }}</flux:link>
                                </flux:table.cell>
                                @break
                            @case ('worker_type')
                                <flux:table.cell wire:key="{{ $transfer->id }}-{{ $column }}">
                                    <flux:badge size="sm" :color="$transfer->isOutsource() ? 'sky' : null" inset="top bottom">{{ $transfer->workerTypeLabel() }}</flux:badge>
                                </flux:table.cell>
                                @break
                            @case ('status')
                                <flux:table.cell wire:key="{{ $transfer->id }}-{{ $column }}">
                                    {{-- Outsourced workers due back to CLAB: only a transferred outsource transfer can be, so this badge replaces "Transferred" --}}
                                    @if ($returnTone = $transfer->returnTone())
                                        <flux:badge size="sm" :color="$returnTone === 'overdue' ? 'red' : 'amber'" inset="top bottom" :title="'Contract ends '.$transfer->contract_ends_at->format('d M Y')">
                                            {{ $returnTone === 'overdue' ? 'Overdue to CLAB' : 'Due back '.$transfer->contract_ends_at->format('d M') }}
                                        </flux:badge>
                                    @else
                                        <flux:badge size="sm" :color="$transfer->stageColor()" inset="top bottom">{{ $transfer->stageLabel() }}</flux:badge>
                                        <x-done-badge :record="$transfer" inset="top bottom" />
                                    @endif
                                </flux:table.cell>
                                @break
                            @default
                                <x-list-cell :list="\App\Support\Lists\LocalTransferList::class" :record="$transfer" :$column />
                        @endswitch
                    @endforeach
                    <flux:table.cell sticky align="end" class="sticky-col">
                        <flux:dropdown position="bottom" align="end">
                            <flux:button variant="ghost" size="sm" icon="ellipsis" inset="top bottom" aria-label="Actions for {{ $transfer->reference_no }}" />
                            <flux:menu>
                                <flux:menu.item icon="eye" :href="route('local-transfers.show', $transfer)" wire:navigate>View details</flux:menu.item>
                                @if ($transfer->isDraft())
                                    @can('edit-module', 'local-transfer')
                                        <flux:menu.item icon="pencil" :href="route('local-transfers.edit', $transfer)" wire:navigate>Edit</flux:menu.item>
                                    @endcan
                                @elseif ($transfer->canGenerateContract() && ! $transfer->hasContract())
                                    <flux:menu.item icon="file-text" :href="route('local-transfers.show', [$transfer, 'action' => 'contract'])" wire:navigate>Generate Contract</flux:menu.item>
                                @elseif ($transfer->canHandOver())
                                    <flux:menu.item icon="handshake" :href="route('local-transfers.show', [$transfer, 'action' => 'handover'])" wire:navigate>Handover</flux:menu.item>
                                @endif
                                @if ($transfer->hasContract())
                                    <flux:menu.item icon="printer" :href="route('local-transfers.contract', $transfer)" target="_blank">Print contract</flux:menu.item>
                                @endif
                                <x-tag-menu :model="'rowTags.'.$transfer->id" :tags="$rowTags[$transfer->id] ?? []" />
                                @if ($transfer->canCancel())
                                    <flux:menu.separator />
                                    <flux:menu.item icon="undo-2" variant="danger" :href="route('local-transfers.show', [$transfer, 'action' => 'cancel'])" wire:navigate>Cancel transfer</flux:menu.item>
                                @endif
                            </flux:menu>
                        </flux:dropdown>
                    </flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell :colspan="count($this->shownColumns) + 2">
                        <div class="table-empty">
                            <flux:heading>No transfers found</flux:heading>
                            <flux:text>Try a different search or clear the filters.</flux:text>
                            <flux:button size="sm" wire:click="clearFilters">Clear filters</flux:button>
                        </div>
                    </flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>
</flux:card>

<x-remove-tag-modal type="local_transfer" :$tag :total="$this->transfers->total()" />
