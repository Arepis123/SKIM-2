<div class="list-page">
    <x-breadcrumbs :items="[
        ['label' => 'Contractor'],
        ['label' => 'All Contractors', 'href' => route('contractors.index')],
    ]" />

    <div class="list-header">
        <div>
            <flux:heading size="xl" level="1">All Contractors</flux:heading>
            <flux:subheading>{{ number_format($this->contractors->total()) }} {{ Str::plural('contractor', $this->contractors->total()) }}</flux:subheading>
        </div>
    </div>

    <div class="filter-area">
        {{-- Filter bar --}}
        <div class="list-filters">
            <flux:input
                wire:model.live.debounce.300ms="search"
                icon="search"
                placeholder="Search CLAB ID, company, SSM, PIC or address..."
                clearable
                class="list-search"
            />

            <flux:select wire:model.live="status" variant="listbox" placeholder="All statuses" class="list-status" clearable>
                @foreach (\App\Models\Contractor::STATUSES as $key => $meta)
                    <flux:select.option :value="$key">
                        {{ $meta['label'] }} ({{ $this->statusCounts[$key] ?? 0 }})
                    </flux:select.option>
                @endforeach
            </flux:select>

            {{-- Pro: popover with the less-used filters --}}
            <flux:dropdown position="bottom" align="start">
                <flux:button>
                    Filters
                    @if ($this->advancedFilterCount())
                        <flux:badge size="sm" color="teal" class="filter-count">{{ $this->advancedFilterCount() }}</flux:badge>
                    @endif
                </flux:button>

                <flux:popover class="filter-popover">
                    <div class="filter-popover-body">
                    <flux:select wire:model.live="membership" variant="listbox" label="CLAB membership" placeholder="Any CLAB membership" clearable>
                        @foreach (\App\Models\Contractor::MEMBERSHIP_STATUSES as $key => $meta)
                            <flux:select.option :value="$key">
                                {{ $meta['label'] }} ({{ $this->membershipCounts[$key] ?? 0 }})
                            </flux:select.option>
                        @endforeach
                    </flux:select>

                    <flux:select wire:model.live="cidb" variant="listbox" label="CIDB membership" placeholder="Any CIDB membership" clearable>
                        @foreach (\App\Models\Contractor::CIDB_STATUSES as $key => $meta)
                            <flux:select.option :value="$key">
                                {{ $meta['label'] }} ({{ $this->cidbCounts[$key] }})
                            </flux:select.option>
                        @endforeach
                    </flux:select>

                    <flux:select wire:model.live="state" variant="listbox" label="HQ state" placeholder="Any state" searchable clearable>
                        @foreach ($this->states as $stateName)
                            <flux:select.option :value="$stateName">{{ $stateName }}</flux:select.option>
                        @endforeach
                    </flux:select>

                    <flux:select wire:model.live="grade" variant="listbox" label="CIDB grade" placeholder="Any grade" clearable>
                        @foreach ($this->grades as $gradeName)
                            <flux:select.option :value="$gradeName">{{ $gradeName }}</flux:select.option>
                        @endforeach
                    </flux:select>

                    <flux:separator variant="subtle" />

                    <flux:switch wire:model.live="expiring" label="Expiring within 60 days" description="CIDB or membership expiry is coming up." />
                    </div>
                </flux:popover>
            </flux:dropdown>

            {{-- Saved views, beside the filters they keep --}}
            <x-saved-views :views="$this->savedViews" :active="$this->activeViewId" :can-save="$this->hasFilters()" />

            @if ($this->hasFilters())
                <flux:button variant="filled" wire:click="clearFilters">Clear filters</flux:button>
            @endif
        </div>

        {{-- Active filter chips --}}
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
        {{-- Pro: table with sorting + pagination --}}
        <flux:table :paginate="$this->contractors" bleed>
            <flux:table.columns>
                <flux:table.column sticky class="sticky-col" :sortable="true" :sorted="$sortBy === 'clab_id'" :direction="$sortDirection" wire:click="sort('clab_id')">CLAB ID</flux:table.column>
                {{-- After CLAB ID, the columns each user picked, in their order (Edit columns, in the gear menu) --}}
                <x-list-headings :list="\App\Support\Lists\ContractorList::class" :columns="$this->shownColumns" :$sortBy :$sortDirection />
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($this->contractors as $contractor)
                    <flux:table.row :key="$contractor->id" class="hover-row">
                        <flux:table.cell sticky class="sticky-col">{{ $contractor->clab_id }}</flux:table.cell>
                        @foreach ($this->shownColumns as $column)
                            @switch ($column)
                                @case ('name')
                                    <flux:table.cell wire:key="{{ $contractor->id }}-{{ $column }}" variant="strong"><flux:link :href="route('contractors.show', $contractor)" variant="ghost" wire:navigate>{{ $contractor->name }}</flux:link></flux:table.cell>
                                    @break
                                @case ('status')
                                    <flux:table.cell wire:key="{{ $contractor->id }}-{{ $column }}">
                                        <flux:badge size="sm" :color="$contractor->statusColor()" inset="top bottom">{{ $contractor->statusLabel() }}</flux:badge>
                                    </flux:table.cell>
                                    @break
                                @case ('cidb_grade')
                                    <flux:table.cell wire:key="{{ $contractor->id }}-{{ $column }}">
                                        <flux:badge size="sm" color="zinc" inset="top bottom">{{ $contractor->cidb_grade }}</flux:badge>
                                    </flux:table.cell>
                                    @break
                                @case ('cidb_expires_at')
                                    <flux:table.cell wire:key="{{ $contractor->id }}-{{ $column }}"><x-expiry-date :date="$contractor->cidb_expires_at" /></flux:table.cell>
                                    @break
                                @case ('membership_status')
                                    <flux:table.cell wire:key="{{ $contractor->id }}-{{ $column }}">
                                        <flux:badge size="sm" :color="$contractor->membershipColor()" inset="top bottom">{{ $contractor->membershipLabel() }}</flux:badge>
                                    </flux:table.cell>
                                    @break
                                @case ('membership_expires_at')
                                    <flux:table.cell wire:key="{{ $contractor->id }}-{{ $column }}"><x-expiry-date :date="$contractor->membership_expires_at" :prefix="$contractor->membership_status !== 'expired'" /></flux:table.cell>
                                    @break
                                @default
                                    <x-list-cell :list="\App\Support\Lists\ContractorList::class" :record="$contractor" :$column />
                            @endswitch
                        @endforeach
                        <flux:table.cell sticky align="end" class="sticky-col">
                            <flux:dropdown position="bottom" align="end">
                                <flux:button variant="ghost" size="sm" icon="ellipsis" inset="top bottom" aria-label="Actions for {{ $contractor->name }}" />
                                <flux:menu>
                                    <flux:menu.item icon="eye" :href="route('contractors.show', $contractor)" wire:navigate>View details</flux:menu.item>
                                    <flux:menu.item icon="users">View workers</flux:menu.item>
                                    @can('edit-module', 'contractor')
                                        <flux:menu.item icon="refresh-cw">Change status</flux:menu.item>
                                    @endcan
                                </flux:menu>
                            </flux:dropdown>
                        </flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell :colspan="count($this->shownColumns) + 2">
                            <div class="table-empty">
                                <flux:heading>No contractors found</flux:heading>
                                <flux:text>Try a different search or clear the filters.</flux:text>
                                <flux:button size="sm" wire:click="clearFilters">Clear filters</flux:button>
                            </div>
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </flux:card>

    <x-save-view-modal example="Selangor G7 expiring" />
    <x-arrange-columns-modal :list="\App\Support\Lists\ContractorList::class" :order="$arranging" />
</div>
