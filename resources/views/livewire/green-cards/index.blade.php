{{-- Renewal > Green Card: the green cards replaced outside a renewal, one row a worker --}}
<div class="list-page">
    @php $edits = auth()->user()->can('edit-module', 'renewal'); @endphp

    <x-breadcrumbs :items="[
        ['label' => 'Renewal'],
        ['label' => 'Green Card'],
    ]" />

    <div class="list-header">
        <div>
            <flux:heading size="xl" level="1">Green Card Replacements</flux:heading>
            <flux:subheading>
                A card lost, or a new passport between renewals. A new worker's card is in VDR, a renewed one in the worker's renewal.
            </flux:subheading>
        </div>

        @if ($edits)
            <flux:button variant="primary" :href="route('green-cards.create')" wire:navigate>New replacement</flux:button>
        @endif
    </div>

    <div class="filter-area">
        <div class="list-filters">
            <flux:input wire:model.live.debounce.300ms="search" icon="search" placeholder="Search workorder, worker, passport, contractor, payment ref. or proforma no..." clearable class="list-search" />

            <flux:select wire:model.live="reason" variant="listbox" placeholder="Any reason" class="list-status" clearable>
                @foreach (\App\Models\GreenCardReplacement::REASONS as $key => $meta)
                    <flux:select.option :value="$key">{{ $meta['label'] }}</flux:select.option>
                @endforeach
            </flux:select>

            <flux:select wire:model.live="status" variant="listbox" placeholder="All statuses" class="list-status" clearable>
                @foreach (\App\Models\GreenCardReplacement::STAGES as $key => $meta)
                    <flux:select.option :value="$key">{{ $meta['label'] }}</flux:select.option>
                @endforeach
            </flux:select>

            @if ($this->hasFilters())
                <flux:button variant="filled" wire:click="clearFilters">Clear filters</flux:button>
            @endif
        </div>
    </div>

    <flux:card class="table-card">
        <flux:table :paginate="$this->replacements" bleed>
            <flux:table.columns>
                <flux:table.column>Workorder no.</flux:table.column>
                <flux:table.column>Worker</flux:table.column>
                <flux:table.column>Contractor</flux:table.column>
                <flux:table.column>Reason</flux:table.column>
                <flux:table.column>Status</flux:table.column>
                <flux:table.column>Opened</flux:table.column>
                <flux:table.column sticky class="sticky-col"><span class="sr-only">Actions</span></flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($this->replacements as $replacement)
                    @php $page = route('green-cards.show', $replacement); @endphp
                    <flux:table.row :key="$replacement->id" class="hover-row">
                        <flux:table.cell variant="strong">
                            <flux:link :href="$page" variant="ghost" wire:navigate>{{ $replacement->workorder_no }}</flux:link>
                        </flux:table.cell>
                        <flux:table.cell class="cell-name">
                            {{ $replacement->name }}
                            <flux:text size="sm">{{ $replacement->passport_no }}</flux:text>
                        </flux:table.cell>
                        <flux:table.cell class="cell-name">{{ $replacement->contractorName() }}</flux:table.cell>
                        <flux:table.cell>{{ $replacement->reasonLabel() }}</flux:table.cell>
                        <flux:table.cell class="cell-wrap">
                            <flux:badge size="sm" :color="$replacement->stageColor()">{{ $replacement->stageLabel() }}</flux:badge>
                            @if ($detail = $replacement->stageDetail())
                                <flux:text size="sm">{{ $detail }}</flux:text>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>
                            {{ $replacement->opened_at->format('d M Y') }}
                            <flux:text size="sm">{{ $replacement->created_by }}</flux:text>
                        </flux:table.cell>
                        <flux:table.cell sticky align="end" class="sticky-col">
                            <flux:dropdown position="bottom" align="end">
                                <flux:button variant="ghost" size="sm" icon="ellipsis" inset="top bottom" aria-label="Actions for {{ $replacement->workorder_no }}" />
                                <flux:menu>
                                    <flux:menu.item icon="eye" :href="$page" wire:navigate>View details</flux:menu.item>
                                    @if ($edits && $replacement->canAskForPayment())
                                        <flux:menu.item icon="banknote" :href="$replacement->paymentPage()" wire:navigate>Request green card payment</flux:menu.item>
                                    @endif
                                </flux:menu>
                            </flux:dropdown>
                        </flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="7">
                            <div class="table-empty">
                                <flux:heading>No green card replacements found</flux:heading>
                                <flux:text>{{ $this->hasFilters() ? 'Try a different search or clear the filters.' : 'The first one opened shows here.' }}</flux:text>
                            </div>
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </flux:card>
</div>
