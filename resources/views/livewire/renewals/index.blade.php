{{-- Renewal > PLKS renewal: every application, from the counter or from e-CLAB, same layout as the other list pages.
     After Workorder no., the columns each user picked, in their order (Edit columns, in the gear menu). --}}
<div class="list-page">
    <x-breadcrumbs :items="[
        ['label' => 'Renewal'],
        ['label' => 'PLKS Renewal', 'href' => route('renewals.index')],
    ]" />

    <div class="list-header">
        <div>
            <flux:heading size="xl" level="1">PLKS Renewal</flux:heading>
            <flux:subheading>Applications to renew Normal workers' work permits: from e-CLAB through its API (with an eCLAB no.), or at the counter when e-CLAB won't take them, usually because the permit has expired or has fewer than {{ \App\Models\PermitRenewal::COUNTER_WITHIN_DAYS }} days left.</flux:subheading>
        </div>

        @can('edit-module', 'renewal')
            <flux:button variant="primary" :href="route('renewals.create')" wire:navigate>New renewal</flux:button>
        @endcan
    </div>

    <x-callout-stack>
        {{-- Ready to process, for those on the Processed list, or rejected in approval and to close off --}}
        @php
            $mine = $this->waitingForMe;
            $names = fn ($renewals): string => $renewals->take(4)->pluck('workorder_no')->join(', ').($renewals->count() > 4 ? ' and '.($renewals->count() - 4).' more' : '');
        @endphp
        @if ($mine->isNotEmpty() && ! $waiting)
            <div class="approval-callout">
                <flux:callout color="amber" icon="user-check" inline>
                    <flux:callout.heading>{{ $mine->count() }} {{ str('renewal')->plural($mine->count()) }} waiting for you</flux:callout.heading>
                    <flux:callout.text>
                        @php [$toCloseOff, $toProcess] = $mine->partition->isToCloseOff(); @endphp
                        {{ $toProcess->isNotEmpty() ? 'To be processed: '.$names($toProcess).'.' : '' }}
                        {{ $toCloseOff->isNotEmpty() ? 'Rejected, to close off: '.$names($toCloseOff).'.' : '' }}
                    </flux:callout.text>
                    <x-slot name="actions">
                        <flux:button size="sm" wire:click="showWaiting">Show them</flux:button>
                    </x-slot>
                </flux:callout>
            </div>
        @endif

        {{-- In approval, at a step of yours: decided in Notifications --}}
        @php $toDecide = $this->waitingForDecision; @endphp
        @if ($toDecide->isNotEmpty())
            <div class="approval-callout">
                <flux:callout color="sky" icon="user-check" inline>
                    <flux:callout.heading>{{ $toDecide->count() }} {{ str('renewal')->plural($toDecide->count()) }} waiting for your decision</flux:callout.heading>
                    <flux:callout.text>{{ $names($toDecide) }}. You decide {{ $toDecide->count() === 1 ? 'it' : 'them' }} in your notifications.</flux:callout.text>
                    <x-slot name="actions">
                        <flux:button size="sm" :href="route('notifications', ['tab' => 'approvals'])" wire:navigate>Open approval requests</flux:button>
                    </x-slot>
                </flux:callout>
            </div>
        @endif
    </x-callout-stack>

    <div class="filter-area">
        <div class="list-filters">
            <flux:input
                wire:model.live.debounce.300ms="search"
                icon="search"
                placeholder="Search workorder no., eCLAB no., contractor, CLAB ID, worker or passport no..."
                clearable
                class="list-search"
            />

            <flux:select wire:model.live="stage" variant="listbox" placeholder="Any stage" class="list-status" clearable>
                @foreach (\App\Models\PermitRenewal::STAGES as $key => $meta)
                    <flux:select.option :value="$key">{{ $meta['label'] }} ({{ $this->stageCounts[$key] ?? 0 }})</flux:select.option>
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
                        <flux:select wire:model.live="followUp" variant="listbox" label="To follow up" placeholder="Any" clearable>
                            @foreach (\App\Models\PermitRenewal::FOLLOW_UPS as $key => $label)
                                <flux:select.option :value="$key">{{ $label }}</flux:select.option>
                            @endforeach
                        </flux:select>

                        <flux:separator variant="subtle" />

                        <flux:switch wire:model.live="waiting" label="Waiting for you" description="Drafts ready for you to process, or rejected ones to close off." />
                    </div>
                </flux:popover>
            </flux:dropdown>

            <x-saved-views :views="$this->savedViews" :active="$this->activeViewId" :can-save="$this->hasFilters()" />

            @if ($this->hasFilters())
                <flux:button variant="filled" wire:click="clearFilters">Clear filters</flux:button>
            @endif

            {{-- Filtered by a colour: take it off them all at once, on every page --}}
            <x-remove-tag-button :$tag :total="$this->renewals->total()" />
        </div>

        @php $followUpLabel = \App\Models\PermitRenewal::FOLLOW_UPS[$followUp] ?? null; @endphp
        @if ($waiting || $followUpLabel)
            <div class="filter-chips">
                @if ($waiting)
                    <flux:badge>
                        Waiting for you
                        <flux:badge.close wire:click="$set('waiting', false)" aria-label="Remove filter Waiting for you" />
                    </flux:badge>
                @endif
                @if ($followUpLabel)
                    <flux:badge>
                        {{ $followUpLabel }}
                        <flux:badge.close wire:click="$set('followUp', '')" :aria-label="'Remove filter '.$followUpLabel" />
                    </flux:badge>
                @endif
            </div>
        @endif
    </div>

    <flux:card class="table-card">
        <flux:table :paginate="$this->renewals" bleed>
            <flux:table.columns>
                <flux:table.column sticky class="sticky-col" :sortable="true" :sorted="$sortBy === 'workorder_no'" :direction="$sortDirection" wire:click="sort('workorder_no')">Workorder no.</flux:table.column>
                <x-list-headings :list="\App\Support\Lists\PermitRenewalList::class" :columns="$this->shownColumns" :$sortBy :$sortDirection />
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($this->renewals as $renewal)
                    <flux:table.row :key="$renewal->id" class="hover-row">
                        <flux:table.cell sticky class="sticky-col">
                            <flux:link :href="route('renewals.show', $renewal)" variant="ghost" wire:navigate>{{ $renewal->workorder_no }}</flux:link>
                            <x-tag-dots :tags="$this->myTags[$renewal->id] ?? null" />
                        </flux:table.cell>
                        @foreach ($this->shownColumns as $column)
                            @switch ($column)
                                @case ('contractor')
                                    <flux:table.cell wire:key="{{ $renewal->id }}-{{ $column }}" variant="strong" class="cell-name">
                                        <flux:link :href="route('contractors.show', $renewal->contractor)" variant="ghost" wire:navigate>{{ $renewal->contractor->name }}</flux:link>
                                    </flux:table.cell>
                                    @break
                                @case ('stage')
                                    <flux:table.cell wire:key="{{ $renewal->id }}-{{ $column }}">
                                        <flux:badge size="sm" :color="$renewal->stageColor()" inset="top bottom">{{ $renewal->stageLabel() }}</flux:badge>
                                        @if ($renewal->held_count)
                                            <flux:badge size="sm" color="amber" icon="clock" inset="top bottom">{{ $renewal->held_count }} on hold</flux:badge>
                                        @endif
                                        <x-done-badge :record="$renewal" inset="top bottom" />
                                    </flux:table.cell>
                                    @break
                                @default
                                    <x-list-cell :list="\App\Support\Lists\PermitRenewalList::class" :record="$renewal" :$column />
                            @endswitch
                        @endforeach
                        <flux:table.cell sticky align="end" class="sticky-col">
                            <flux:dropdown position="bottom" align="end">
                                <flux:button variant="ghost" size="sm" icon="ellipsis" inset="top bottom" aria-label="Actions for {{ $renewal->workorder_no }}" />
                                <flux:menu>
                                    <flux:menu.item icon="eye" :href="route('renewals.show', $renewal)" wire:navigate>View details</flux:menu.item>
                                    <x-tag-menu :model="'rowTags.'.$renewal->id" :tags="$rowTags[$renewal->id] ?? []" />
                                </flux:menu>
                            </flux:dropdown>
                        </flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell :colspan="count($this->shownColumns) + 2">
                            <div class="table-empty">
                                <flux:heading>No renewals found</flux:heading>
                                @if ($this->hasFilters())
                                    <flux:text>Try a different search or clear the filters.</flux:text>
                                    <flux:button size="sm" wire:click="clearFilters">Clear filters</flux:button>
                                @else
                                    <flux:text>Applications appear here once keyed in at the counter or received from e-CLAB.</flux:text>
                                @endif
                            </div>
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </flux:card>

    <x-save-view-modal example="e-CLAB, with JIM" />

    <x-arrange-columns-modal :list="\App\Support\Lists\PermitRenewalList::class" :order="$arranging" />

    <x-remove-tag-modal type="renewal" :$tag :total="$this->renewals->total()" />
</div>
