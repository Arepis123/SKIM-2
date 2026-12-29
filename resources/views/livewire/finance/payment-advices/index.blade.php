{{-- Finance > Payment Advices: one row per advice. Same layout as the other list pages. After P.A. no., the columns each user picked, in their order (Edit columns, in the gear menu). --}}
<div class="list-page">
    <x-breadcrumbs :items="[
        ['label' => 'Finance'],
        ['label' => 'Payment Advices', 'href' => route('finance.advices.index')],
    ]" />

    <div class="list-header">
        <div>
            <flux:heading size="xl" level="1">Payment Advices</flux:heading>
            <flux:subheading>What contractors are asked to pay. Once paid, its receipt is issued from it.</flux:subheading>
        </div>

        @can('edit-module', 'finance')
            <flux:button variant="primary" :href="route('finance.advices.create')" wire:navigate>New payment advice</flux:button>
        @endcan
    </div>

    @php
        $stats = $this->stats;
        $rm = fn (float $amount) => 'RM '.number_format($amount, 2);
        $count = fn (int $n) => number_format($n).' '.($n === 1 ? 'advice' : 'advices');
    @endphp
    <flux:card class="stat-strip">
        <x-stat label="Awaiting payment" icon="clock" color="violet" :value="$rm($stats['waiting']['total'])" :href="route('finance.advices.index', ['status' => 'waiting'])">
            {{ $count($stats['waiting']['count']) }}
        </x-stat>

        <x-stat label="Waiting over {{ \App\Models\PaymentAdvice::LATE_DAYS }} days" icon="calendar-clock" color="amber" :value="$rm($stats['late']['total'])" :href="route('finance.advices.index', ['status' => 'waiting', 'to' => $this->lateBefore()->toDateString()])">
            {{ $count($stats['late']['count']) }}
        </x-stat>

        <x-stat label="Issued this month" icon="send" color="blue" :value="$rm($stats['issued']['total'])" :href="route('finance.advices.index', ['from' => today()->startOfMonth()->toDateString(), 'to' => today()->endOfMonth()->toDateString()])">
            {{ $count($stats['issued']['count']) }}, without withdrawn ones
        </x-stat>

        <x-stat label="Paid this month" icon="banknote" color="teal" :value="$rm($stats['paid']['total'])" :href="route('finance.advices.index', ['status' => 'paid'])">
            {{ $count($stats['paid']['count']) }}, by receipt date
        </x-stat>
    </flux:card>

    <div class="filter-area">
        <div class="list-filters">
            <flux:input
                wire:model.live.debounce.300ms="search"
                icon="search"
                placeholder="Search P.A. no., contractor, CLAB ID or receipt no...."
                clearable
                class="list-search"
            />

            <flux:select wire:model.live="type" variant="listbox" searchable placeholder="All payment types" class="list-status" clearable>
                @foreach (\App\Models\Receipt::types($type) as $key => $meta)
                    <flux:select.option :value="$key">{{ $meta['label'] }}</flux:select.option>
                @endforeach
            </flux:select>

            <flux:select wire:model.live="status" variant="listbox" placeholder="All statuses" class="list-status" clearable>
                @foreach (\App\Models\PaymentAdvice::STATUSES as $key => $meta)
                    <flux:select.option :value="$key">{{ $meta['label'] }}</flux:select.option>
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
    </div>

    <flux:card class="table-card">
        <flux:table :paginate="$this->advices" bleed>
            <flux:table.columns>
                <flux:table.column sticky class="sticky-col" :sortable="true" :sorted="$sortBy === 'advice_no'" :direction="$sortDirection" wire:click="sort('advice_no')">P.A. no.</flux:table.column>
                <x-list-headings :list="\App\Support\Lists\PaymentAdviceList::class" :columns="$this->shownColumns" :$sortBy :$sortDirection />
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($this->advices as $advice)
                    <flux:table.row :key="$advice->id" class="hover-row">
                        <flux:table.cell sticky class="sticky-col">
                            <flux:link :href="route('finance.advices.show', $advice)" variant="ghost" wire:navigate>{{ $advice->advice_no }}</flux:link>
                        </flux:table.cell>
                        @foreach ($this->shownColumns as $column)
                            @switch ($column)
                                @case ('issued_to')
                                    <flux:table.cell wire:key="{{ $advice->id }}-{{ $column }}" variant="strong" class="cell-name">
                                        @if ($advice->contractor && auth()->user()->canOpen('contractor'))
                                            <flux:link :href="route('contractors.show', $advice->contractor)" variant="ghost" wire:navigate>{{ $advice->issued_to }}</flux:link>
                                        @else
                                            {{ $advice->issued_to }}
                                        @endif
                                    </flux:table.cell>
                                    @break
                                @case ('status')
                                    <flux:table.cell wire:key="{{ $advice->id }}-{{ $column }}">
                                        <flux:badge size="sm" :color="$advice->statusColor()" inset="top bottom" :title="$advice->withdraw_reason">{{ $advice->statusLabel() }}</flux:badge>
                                    </flux:table.cell>
                                    @break
                                @case ('receipt_no')
                                    <flux:table.cell wire:key="{{ $advice->id }}-{{ $column }}">
                                        @if ($advice->receipt)
                                            <flux:link :href="route('finance.receipts.show', $advice->receipt)" variant="ghost" wire:navigate>{{ $advice->receipt->receipt_no }}</flux:link>
                                        @else
                                            –
                                        @endif
                                    </flux:table.cell>
                                    @break
                                @default
                                    <x-list-cell :list="\App\Support\Lists\PaymentAdviceList::class" :record="$advice" :$column />
                            @endswitch
                        @endforeach
                        <flux:table.cell sticky align="end" class="sticky-col">
                            <flux:dropdown position="bottom" align="end">
                                <flux:button variant="ghost" size="sm" icon="ellipsis" inset="top bottom" aria-label="Actions for {{ $advice->advice_no }}" />
                                <flux:menu>
                                    <flux:menu.item icon="eye" :href="route('finance.advices.show', $advice)" wire:navigate>View details</flux:menu.item>
                                    <flux:menu.item icon="printer" :href="route('finance.advices.print', $advice)" target="_blank">Print payment advice</flux:menu.item>
                                    @if ($advice->isWaiting())
                                        @can('edit-module', 'finance')
                                            <flux:menu.item icon="receipt-text" :href="route('finance.receipts.create', ['advice' => $advice->id])" wire:navigate>Issue receipt</flux:menu.item>
                                            <flux:menu.item icon="pencil" :href="route('finance.advices.edit', $advice)" wire:navigate>Edit</flux:menu.item>
                                            <flux:menu.separator />
                                            <flux:menu.item icon="undo-2" variant="danger" :href="route('finance.advices.show', [$advice, 'action' => 'withdraw'])" wire:navigate>Withdraw</flux:menu.item>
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
                                <flux:heading>No payment advices found</flux:heading>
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
    <x-arrange-columns-modal :list="\App\Support\Lists\PaymentAdviceList::class" :order="$arranging" />
</div>
