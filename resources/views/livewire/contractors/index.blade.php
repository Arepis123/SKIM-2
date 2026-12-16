<div class="list-page">
    <x-breadcrumbs :items="[
        ['label' => 'Contractor'],
        ['label' => 'All contractors', 'href' => route('contractors.index')],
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
                <flux:button icon="sliders-horizontal">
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
                <flux:button variant="filled" icon="x" wire:click="clearFilters">Clear filters</flux:button>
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
                <flux:table.column :sortable="true" :sorted="$sortBy === 'name'" :direction="$sortDirection" wire:click="sort('name')">Company</flux:table.column>
                <flux:table.column>SSM No.</flux:table.column>
                <flux:table.column :sortable="true" :sorted="$sortBy === 'state'" :direction="$sortDirection" wire:click="sort('state')">HQ location</flux:table.column>
                <flux:table.column :sortable="true" :sorted="$sortBy === 'pic_name'" :direction="$sortDirection" wire:click="sort('pic_name')">Person in charge</flux:table.column>
                <flux:table.column>Phone</flux:table.column>
                <flux:table.column align="end" :sortable="true" :sorted="$sortBy === 'workers'" :direction="$sortDirection" wire:click="sort('workers')">Workers</flux:table.column>
                <flux:table.column :sortable="true" :sorted="$sortBy === 'status'" :direction="$sortDirection" wire:click="sort('status')">Status</flux:table.column>
                <flux:table.column :sortable="true" :sorted="$sortBy === 'registered_at'" :direction="$sortDirection" wire:click="sort('registered_at')">Registered</flux:table.column>
                <flux:table.column :sortable="true" :sorted="$sortBy === 'cidb_grade'" :direction="$sortDirection" wire:click="sort('cidb_grade')">CIDB grade</flux:table.column>
                <flux:table.column :sortable="true" :sorted="$sortBy === 'cidb_expires_at'" :direction="$sortDirection" wire:click="sort('cidb_expires_at')">CIDB expiry</flux:table.column>
                <flux:table.column :sortable="true" :sorted="$sortBy === 'membership_status'" :direction="$sortDirection" wire:click="sort('membership_status')">Membership</flux:table.column>
                <flux:table.column :sortable="true" :sorted="$sortBy === 'membership_expires_at'" :direction="$sortDirection" wire:click="sort('membership_expires_at')">Membership expiry</flux:table.column>
                <flux:table.column sticky class="sticky-col"><span class="sr-only">Actions</span></flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($this->contractors as $contractor)
                    <flux:table.row :key="$contractor->id" class="hover-row">
                        <flux:table.cell sticky class="sticky-col">{{ $contractor->clab_id }}</flux:table.cell>
                        <flux:table.cell variant="strong"><flux:link :href="route('contractors.show', $contractor)" variant="ghost" wire:navigate>{{ $contractor->name }}</flux:link></flux:table.cell>
                        <flux:table.cell>{{ $contractor->ssm_no }}</flux:table.cell>
                        <flux:table.cell>{{ $contractor->hqLocation() }}</flux:table.cell>
                        <flux:table.cell>{{ $contractor->pic_name }}</flux:table.cell>
                        <flux:table.cell>{{ $contractor->phone }}</flux:table.cell>
                        <flux:table.cell align="end">{{ number_format($contractor->workers) }}</flux:table.cell>
                        <flux:table.cell>
                            <flux:badge size="sm" :color="$contractor->statusColor()" inset="top bottom">{{ $contractor->statusLabel() }}</flux:badge>
                        </flux:table.cell>
                        <flux:table.cell>{{ $contractor->registered_at->format('d M Y') }}</flux:table.cell>
                        <flux:table.cell>
                            <flux:badge size="sm" color="zinc" inset="top bottom">{{ $contractor->cidb_grade }}</flux:badge>
                        </flux:table.cell>
                        <flux:table.cell><x-expiry-date :date="$contractor->cidb_expires_at" /></flux:table.cell>
                        <flux:table.cell>
                            <flux:badge size="sm" :color="$contractor->membershipColor()" inset="top bottom">{{ $contractor->membershipLabel() }}</flux:badge>
                        </flux:table.cell>
                        <flux:table.cell><x-expiry-date :date="$contractor->membership_expires_at" :prefix="$contractor->membership_status !== 'expired'" /></flux:table.cell>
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
                        <flux:table.cell colspan="14">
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
</div>
