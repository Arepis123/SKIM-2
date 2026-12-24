{{-- Finance > All receipts: one row per receipt, with what the ones shown come to. Same layout as the other list pages.
     After Receipt no., the columns each user picked, in their order (Edit columns, in the gear menu). --}}
<div class="list-page">
    <x-breadcrumbs :items="[
        ['label' => 'Finance'],
        ['label' => 'All Receipts', 'href' => route('finance.receipts.index')],
    ]" />

    <div class="list-header">
        <div>
            <flux:heading size="xl" level="1">All Receipts</flux:heading>
            <flux:subheading>CLAB's official receipts for what contractors and others pay. One issued by mistake is cancelled, and keeps its number.</flux:subheading>
        </div>

        @can('edit-module', 'finance')
            <flux:button variant="primary" :href="route('finance.receipts.create')" wire:navigate>New receipt</flux:button>
        @endcan
    </div>

    @include('livewire.finance.partials.stat-strip')

    <div class="filter-area">
        <div class="list-filters">
            <flux:input
                wire:model.live.debounce.300ms="search"
                icon="search"
                placeholder="Search receipt no., payer, CLAB ID or payment reference..."
                clearable
                class="list-search"
            />

            <flux:select wire:model.live="type" variant="listbox" searchable placeholder="All payment types" class="list-status" clearable>
                @foreach (\App\Models\Receipt::TYPES as $key => $meta)
                    <flux:select.option :value="$key">{{ $meta['label'] }}</flux:select.option>
                @endforeach
            </flux:select>

            <flux:select wire:model.live="status" variant="listbox" placeholder="All statuses" class="list-status" clearable>
                @foreach (\App\Models\Receipt::STATUSES as $key => $label)
                    <flux:select.option :value="$key">{{ $label }}</flux:select.option>
                @endforeach
            </flux:select>

            <flux:dropdown position="bottom" align="start">
                <flux:button>
                    Filters
                    @if ($this->advancedFilterCount())
                        <flux:badge size="sm" color="teal" class="filter-count">{{ $this->advancedFilterCount() }}</flux:badge>
                    @endif
                </flux:button>

                <flux:popover class="filter-popover">
                    <div class="filter-popover-body">
                        <flux:date-picker wire:model.live="from" label="From" placeholder="Any date" clearable :max="$to" />
                        <flux:date-picker wire:model.live="to" label="To" placeholder="Any date" clearable :min="$from" />
                        <flux:select wire:model.live="region" variant="listbox" label="Region" placeholder="All regions" clearable>
                            @foreach (\App\Models\Receipt::REGIONS as $key => $label)
                                <flux:select.option :value="$key">{{ $label }}</flux:select.option>
                            @endforeach
                        </flux:select>
                    </div>
                </flux:popover>
            </flux:dropdown>

            <x-saved-views :views="$this->savedViews" :active="$this->activeViewId" :can-save="$this->hasFilters()" />

            @if ($this->hasFilters())
                <flux:button variant="filled" wire:click="clearFilters">Clear filters</flux:button>
            @endif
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

        {{-- What the receipts in the list come to, on every page of it --}}
        @if ($this->hasFilters() && $status !== 'cancelled')
            <flux:text size="sm">
                {{ number_format($this->shownTotal['count']) }} {{ str('receipt')->plural($this->shownTotal['count']) }},
                <strong>RM {{ number_format($this->shownTotal['total'], 2) }}</strong> in all. Cancelled receipts are not counted.
            </flux:text>
        @endif
    </div>

    <flux:card class="table-card">
        <flux:table :paginate="$this->receipts" bleed>
            <flux:table.columns>
                <flux:table.column sticky class="sticky-col" :sortable="true" :sorted="$sortBy === 'receipt_no'" :direction="$sortDirection" wire:click="sort('receipt_no')">Receipt no.</flux:table.column>
                <x-list-headings :list="\App\Support\Lists\ReceiptList::class" :columns="$this->shownColumns" :$sortBy :$sortDirection />
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($this->receipts as $receipt)
                    <flux:table.row :key="$receipt->id" class="hover-row">
                        <flux:table.cell sticky class="sticky-col">
                            <flux:link :href="route('finance.receipts.show', $receipt)" variant="ghost" wire:navigate>{{ $receipt->receipt_no }}</flux:link>
                        </flux:table.cell>
                        @foreach ($this->shownColumns as $column)
                            @switch ($column)
                                @case ('received_from')
                                    <flux:table.cell wire:key="{{ $receipt->id }}-{{ $column }}" variant="strong" class="cell-name">
                                        @if ($receipt->contractor && auth()->user()->canOpen('contractor'))
                                            <flux:link :href="route('contractors.show', $receipt->contractor)" variant="ghost" wire:navigate>{{ $receipt->received_from }}</flux:link>
                                        @else
                                            {{ $receipt->received_from }}
                                        @endif
                                    </flux:table.cell>
                                    @break
                                @case ('status')
                                    <flux:table.cell wire:key="{{ $receipt->id }}-{{ $column }}">
                                        <flux:badge size="sm" :color="$receipt->statusColor()" inset="top bottom" :title="$receipt->cancel_reason">{{ $receipt->statusLabel() }}</flux:badge>
                                    </flux:table.cell>
                                    @break
                                @default
                                    <x-list-cell :list="\App\Support\Lists\ReceiptList::class" :record="$receipt" :$column />
                            @endswitch
                        @endforeach
                        <flux:table.cell sticky align="end" class="sticky-col">
                            <flux:dropdown position="bottom" align="end">
                                <flux:button variant="ghost" size="sm" icon="ellipsis" inset="top bottom" aria-label="Actions for {{ $receipt->receipt_no }}" />
                                <flux:menu>
                                    <flux:menu.item icon="eye" :href="route('finance.receipts.show', $receipt)" wire:navigate>View details</flux:menu.item>
                                    <flux:menu.item icon="printer" :href="route('finance.receipts.print', $receipt)" target="_blank">Print receipt</flux:menu.item>
                                    @if (! $receipt->isCancelled())
                                        @can('edit-module', 'finance')
                                            <flux:menu.item icon="pencil" :href="route('finance.receipts.edit', $receipt)" wire:navigate>Edit</flux:menu.item>
                                            <flux:menu.separator />
                                            <flux:menu.item icon="undo-2" variant="danger" :href="route('finance.receipts.show', [$receipt, 'action' => 'cancel'])" wire:navigate>Cancel receipt</flux:menu.item>
                                        @endcan
                                    @endif
                                </flux:menu>
                            </flux:dropdown>
                        </flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell :colspan="count($this->shownColumns) + 2">
                            <div class="table-empty">
                                <flux:heading>No receipts found</flux:heading>
                                @if ($this->hasFilters())
                                    <flux:text>Try a different search or clear the filters.</flux:text>
                                    <flux:button size="sm" wire:click="clearFilters">Clear filters</flux:button>
                                @else
                                    <flux:text>The first one issued shows here.</flux:text>
                                @endif
                            </div>
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </flux:card>

    <x-save-view-modal example="Renewals this month" />
    <x-arrange-columns-modal :list="\App\Support\Lists\ReceiptList::class" :order="$arranging" />
</div>
