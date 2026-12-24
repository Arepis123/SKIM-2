{{-- Labour > All labours: same layout as Contractor > All contractors --}}
@php
    $editsLabour = auth()->user()->can('edit-module', 'labour');
    $opensContractor = auth()->user()->can('module', 'contractor');
@endphp

<div class="list-page">
    <x-breadcrumbs :items="[
        ['label' => 'Labour'],
        ['label' => 'All Labours', 'href' => route('labour.workers')],
    ]" />

    <div class="list-header">
        <div>
            <flux:heading size="xl" level="1">All Labours</flux:heading>
            <flux:subheading>{{ number_format($this->workers->total()) }} {{ Str::plural('worker', $this->workers->total()) }}</flux:subheading>
        </div>
    </div>

    <div class="filter-area">
        {{-- Filter bar --}}
        <div class="list-filters">
            <flux:input
                wire:model.live.debounce.300ms="search"
                icon="search"
                placeholder="Search name, passport or permit no., contractor or CLAB ID..."
                clearable
                class="list-search"
            />

            <flux:select wire:model.live="status" variant="listbox" placeholder="All statuses" class="list-status" clearable>
                @foreach (\App\Models\Worker::STATUSES as $key => $meta)
                    <flux:select.option :value="$key">
                        {{ $meta['label'] }} ({{ number_format($this->statusCounts[$key] ?? 0) }})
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
                        <flux:select wire:model.live="substatus" variant="listbox" label="Substatus" placeholder="Any substatus" searchable clearable>
                            @foreach (\App\Support\OptionLists::filterValues('substatuses') as $option)
                                <flux:select.option :value="$option">{{ $option }}</flux:select.option>
                            @endforeach
                        </flux:select>

                        <flux:select wire:model.live="type" variant="listbox" label="Type" placeholder="Any type" clearable>
                            @foreach (\App\Models\Worker::TYPES as $key => $label)
                                <flux:select.option :value="$key">{{ $label }}</flux:select.option>
                            @endforeach
                        </flux:select>

                        <flux:select wire:model.live="nationality" variant="listbox" label="Nationality" placeholder="Any nationality" clearable>
                            @foreach ($this->nationalities as $option)
                                <flux:select.option :value="$option">{{ $option }}</flux:select.option>
                            @endforeach
                        </flux:select>

                        <flux:select wire:model.live="passport" variant="listbox" label="Passport expires" placeholder="Any time" clearable>
                            @foreach (\App\Models\Worker::PASSPORT_EXPIRY as $key => $band)
                                <flux:select.option :value="$key">{{ $band['label'] }}</flux:select.option>
                            @endforeach
                        </flux:select>

                        <flux:select wire:model.live="limit" variant="listbox" label="13-year limit" placeholder="Any" clearable>
                            @foreach (\App\Models\Worker::WORK_LIMIT as $key => $tone)
                                <flux:select.option :value="$key">{{ $tone['label'] }}</flux:select.option>
                            @endforeach
                        </flux:select>

                        <flux:separator variant="subtle" />

                        <flux:switch wire:model.live="expiring" label="Expiring within 60 days" description="Work permit or passport expiry is coming up." />

                        <flux:switch wire:model.live="reportDue" label="Police report due" :description="'Still active '.\App\Models\Worker::POLICE_REPORT_AFTER_MONTHS.' months after the work permit expired.'" />

                        <flux:switch wire:model.live="added" label="Added this month" :description="'Records added since '.today()->startOfMonth()->format('j F').'.'" />

                        <flux:switch wire:model.live="clab" label="Held by CLAB" description="Returned to CLAB, waiting for a new contractor." />
                    </div>
                </flux:popover>
            </flux:dropdown>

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
        <flux:table :paginate="$this->workers" bleed>
            <flux:table.columns>
                <flux:table.column sticky class="sticky-col" :sortable="true" :sorted="$sortBy === 'passport_no'" :direction="$sortDirection" wire:click="sort('passport_no')">Passport no.</flux:table.column>
                {{-- After Passport no., the columns each user picked, in their order (Edit columns, in the gear menu) --}}
                <x-list-headings :list="\App\Support\Lists\WorkerList::class" :columns="$this->shownColumns" :$sortBy :$sortDirection />
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($this->workers as $worker)
                    <flux:table.row :key="$worker->id" class="hover-row">
                        <flux:table.cell sticky class="sticky-col">{{ $worker->passport_no }}</flux:table.cell>
                        @foreach ($this->shownColumns as $column)
                            @switch ($column)
                                @case ('name')
                                    <flux:table.cell wire:key="{{ $worker->id }}-{{ $column }}" variant="strong">
                                        <flux:link :href="route('labour.workers.show', $worker)" variant="ghost" wire:navigate>{{ $worker->name }}</flux:link>
                                    </flux:table.cell>
                                    @break
                                @case ('contractor')
                                    <flux:table.cell wire:key="{{ $worker->id }}-{{ $column }}">
                                        <flux:link :href="route('contractors.show', ['contractor' => $worker->contractor, 'tab' => 'workers'])" variant="ghost" wire:navigate>{{ $worker->contractor->name }}</flux:link>
                                    </flux:table.cell>
                                    @break
                                @case ('status')
                                    <flux:table.cell wire:key="{{ $worker->id }}-{{ $column }}">
                                        <flux:badge size="sm" :color="$worker->statusColor()" inset="top bottom">{{ $worker->statusLabel() }}</flux:badge>
                                    </flux:table.cell>
                                    @break
                                @case ('permit_expires_at')
                                @case ('passport_expires_at')
                                @case ('contract_expires_at')
                                    <flux:table.cell wire:key="{{ $worker->id }}-{{ $column }}"><x-expiry-date :date="$worker->{$column}" /></flux:table.cell>
                                    @break
                                @default
                                    <x-list-cell :list="\App\Support\Lists\WorkerList::class" :record="$worker" :$column />
                            @endswitch
                        @endforeach
                        <flux:table.cell sticky align="end" class="sticky-col">
                            <flux:dropdown position="bottom" align="end">
                                <flux:button variant="ghost" size="sm" icon="ellipsis" inset="top bottom" aria-label="Actions for {{ $worker->name }}" />
                                <flux:menu>
                                    <flux:menu.item icon="eye" :href="route('labour.workers.show', $worker)" wire:navigate>View details</flux:menu.item>
                                    @if ($worker->contractor && $opensContractor)
                                        <flux:menu.item icon="building" :href="route('contractors.show', ['contractor' => $worker->contractor, 'tab' => 'workers'])" wire:navigate>View contractor</flux:menu.item>
                                    @endif
                                    @if ($editsLabour)
                                        <flux:menu.item icon="refresh-cw" :href="route('labour.change-status', ['worker' => $worker->id])" wire:navigate>Change status</flux:menu.item>
                                        <flux:menu.item icon="calendar" :href="route('labour.leave.create', ['worker' => $worker->id])" wire:navigate>Apply for leave</flux:menu.item>
                                    @endif
                                </flux:menu>
                            </flux:dropdown>
                        </flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell :colspan="count($this->shownColumns) + 2">
                            <div class="table-empty">
                                <flux:heading>No workers found</flux:heading>
                                <flux:text>Try a different search or clear the filters.</flux:text>
                                <flux:button size="sm" wire:click="clearFilters">Clear filters</flux:button>
                            </div>
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </flux:card>

    <x-save-view-modal example="Bangladesh, permit expiring" />
    <x-arrange-columns-modal :list="\App\Support\Lists\WorkerList::class" :order="$arranging" />
</div>
