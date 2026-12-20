{{-- VDR > All VDRs: every workorder, same layout as the other list pages --}}
<div class="list-page">
    <x-breadcrumbs :items="[
        ['label' => 'VDR'],
        ['label' => 'All VDRs', 'href' => route('vdr.workorders.index')],
    ]" />

    <div class="list-header">
        <div>
            <flux:heading size="xl" level="1">All VDRs</flux:heading>
            <flux:subheading>Bring in new foreign workers for contractors, within the quota the government approved for each workorder.</flux:subheading>
        </div>

        @can('edit-module', 'vdr')
            <flux:button variant="primary" :href="route('vdr.workorders.create')" wire:navigate>New workorder</flux:button>
        @endcan
    </div>

    @include('livewire.vdr.partials.stat-strip')

    <x-callout-stack>
        {{-- Steps of the approval chain that are yours to do --}}
        @php $mine = $this->waitingForMe; @endphp
        @if ($mine->isNotEmpty() && ! $waiting)
            <div class="approval-callout">
                <flux:callout color="amber" icon="user-check" inline>
                    <flux:callout.heading>{{ $mine->count() }} {{ str('batch')->plural($mine->count()) }} waiting for you</flux:callout.heading>
                    <flux:callout.text>
                        {{ $mine->take(4)->map(fn ($batch) => 'Batch '.$batch->batch_no.' ('.\App\Models\VdrBatch::APPROVAL_STEPS[$batch->approval_step]['label'].')')->join(', ') }}{{ $mine->count() > 4 ? ', and '.($mine->count() - 4).' more' : '' }}.
                    </flux:callout.text>
                    <x-slot name="actions">
                        <flux:button size="sm" wire:click="showWaiting">Show them</flux:button>
                    </x-slot>
                </flux:callout>
            </div>
        @endif

        {{-- Outsourced workers whose contract ends within 60 days or has ended --}}
        @php $dueBatches = $this->dueBackBatches; @endphp
        @if ($dueBatches->isNotEmpty() && ! $dueBack)
            @php $overdue = $dueBatches->filter(fn ($batch) => $batch->contract_ends_at->isPast())->count(); @endphp
            <div class="approval-callout">
                <flux:callout :color="$overdue ? 'red' : 'amber'" icon="calendar" inline>
                    <flux:callout.heading>{{ $dueBatches->count() }} outsource {{ str('batch')->plural($dueBatches->count()) }} due back to CLAB{{ $overdue ? ', '.$overdue.' overdue' : '' }}</flux:callout.heading>
                    <flux:callout.text>
                        Their workers' contracts end within 60 days or have ended: {{ $dueBatches->take(4)->map(fn ($batch) => 'batch '.$batch->batch_no.' ('.$batch->contract_ends_at->format('d M Y').')')->join(', ') }}{{ $dueBatches->count() > 4 ? ', and '.($dueBatches->count() - 4).' more' : '' }}.
                    </flux:callout.text>
                    <x-slot name="actions">
                        <flux:button size="sm" wire:click="showDueBack">Show them</flux:button>
                    </x-slot>
                </flux:callout>
            </div>
        @endif
    </x-callout-stack>

    {{-- Normal and Outsource workorders never mix: the legacy system kept them in separate modules --}}
    <div>
        <flux:tabs wire:model.live="workerType" scrollable>
            <flux:tab name="all">
                All
                <flux:badge size="sm" class="tab-count">{{ $this->typeCounts['all'] }}</flux:badge>
            </flux:tab>
            @foreach (\App\Models\Worker::TYPES as $key => $label)
                <flux:tab :name="$key">
                    {{ $label }}
                    <flux:badge size="sm" class="tab-count">{{ $this->typeCounts[$key] ?? 0 }}</flux:badge>
                </flux:tab>
            @endforeach
        </flux:tabs>
        <div class="tab-note">
            <flux:text>{{ \App\Models\VdrWorkorder::WORKER_TYPE_NOTES[$workerType] ?? 'Each workorder is for Normal or Outsource workers, never both.' }}</flux:text>
        </div>
    </div>

    <div class="filter-area">
        <div class="list-filters">
            <flux:input
                wire:model.live.debounce.300ms="search"
                icon="search"
                placeholder="Search workorder no., contractor, CLAB ID or approval no..."
                clearable
                class="list-search"
            />

            <flux:select wire:model.live="stage" variant="listbox" placeholder="Any batch stage" class="list-status" clearable>
                @foreach (\App\Models\VdrBatch::STAGES as $key => $meta)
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
                        <flux:select wire:model.live="quota" variant="listbox" label="Quota" placeholder="Any" clearable>
                            @foreach (\App\Models\VdrWorkorder::QUOTA_STATES as $key => $label)
                                <flux:select.option :value="$key">{{ $label }} ({{ $this->quotaCounts[$key] }})</flux:select.option>
                            @endforeach
                        </flux:select>

                        <flux:separator variant="subtle" />

                        <flux:switch wire:model.live="waiting" label="Waiting for you" description="A batch is at an approval step that is yours." />

                        <flux:switch wire:model.live="dueBack" label="Due back to CLAB" description="Outsourced workers whose contract ends within 60 days or has ended." />
                    </div>
                </flux:popover>
            </flux:dropdown>

            <x-saved-views :views="$this->savedViews" :active="$this->activeViewId" :can-save="$this->hasFilters()" />

            @if ($this->hasFilters())
                <flux:button variant="filled" wire:click="clearFilters">Clear filters</flux:button>
            @endif

            <x-remove-tag-button :$tag :total="$this->workorders->total()" />
        </div>

        @php $quotaLabel = \App\Models\VdrWorkorder::QUOTA_STATES[$quota] ?? null; @endphp
        @if ($quotaLabel || $waiting || $dueBack)
            <div class="filter-chips">
                @if ($quotaLabel)
                    <flux:badge>
                        Quota: {{ $quotaLabel }}
                        <flux:badge.close wire:click="$set('quota', '')" :aria-label="'Remove filter Quota: '.$quotaLabel" />
                    </flux:badge>
                @endif
                @if ($waiting)
                    <flux:badge>
                        Waiting for you
                        <flux:badge.close wire:click="$set('waiting', false)" aria-label="Remove filter Waiting for you" />
                    </flux:badge>
                @endif
                @if ($dueBack)
                    <flux:badge>
                        Due back to CLAB
                        <flux:badge.close wire:click="$set('dueBack', false)" aria-label="Remove filter Due back to CLAB" />
                    </flux:badge>
                @endif
            </div>
        @endif
    </div>

    <flux:card class="table-card">
        <flux:table :paginate="$this->workorders" bleed>
            <flux:table.columns>
                <flux:table.column sticky class="sticky-col" :sortable="true" :sorted="$sortBy === 'workorder_no'" :direction="$sortDirection" wire:click="sort('workorder_no')">Workorder no.</flux:table.column>
                <flux:table.column :sortable="true" :sorted="$sortBy === 'contractor'" :direction="$sortDirection" wire:click="sort('contractor')">Contractor</flux:table.column>
                <flux:table.column>Quota used</flux:table.column>
                <flux:table.column align="end">Left</flux:table.column>
                <flux:table.column :sortable="true" :sorted="$sortBy === 'expires_at'" :direction="$sortDirection" wire:click="sort('expires_at')">Quota expiry</flux:table.column>
                <flux:table.column>Latest batch</flux:table.column>
                <flux:table.column :sortable="true" :sorted="$sortBy === 'submitted_at'" :direction="$sortDirection" wire:click="sort('submitted_at')">Submitted</flux:table.column>
                <flux:table.column sticky class="sticky-col"><span class="sr-only">Actions</span></flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($this->workorders as $workorder)
                    @php
                        $approved = $workorder->quotaApproved();
                        $used = $workorder->quotaUsed();
                        $latest = $workorder->latestBatch;
                    @endphp
                    <flux:table.row :key="$workorder->id" class="hover-row">
                        <flux:table.cell sticky class="sticky-col">
                            <flux:link :href="route('vdr.workorders.show', $workorder)" variant="ghost" wire:navigate>{{ $workorder->workorder_no }}</flux:link>
                            <x-tag-dots :tags="$this->myTags[$workorder->id] ?? null" />
                            <div class="mt-1">
                                <flux:badge size="sm" :color="$workorder->isOutsource() ? 'sky' : null">{{ $workorder->workerTypeLabel() }}</flux:badge>
                            </div>
                        </flux:table.cell>
                        <flux:table.cell variant="strong" class="cell-name">
                            <flux:link :href="route('contractors.show', $workorder->contractor)" variant="ghost" wire:navigate>{{ $workorder->contractor->name }}</flux:link>
                        </flux:table.cell>
                        <flux:table.cell>
                            <div class="flex items-center gap-3">
                                <span class="tabular">{{ $used }} / {{ $approved }}</span>
                                <div class="w-20">
                                    <flux:progress :value="$approved ? round($used / $approved * 100) : 0" />
                                </div>
                            </div>
                        </flux:table.cell>
                        <flux:table.cell align="end" variant="strong" class="tabular">{{ $workorder->quotaLeft() }}</flux:table.cell>
                        <flux:table.cell>
                            @php $tone = $workorder->quota?->expiryTone(); @endphp
                            <span @class(['expiry-'.$tone => $tone])>{{ $workorder->quota?->expires_at->format('d M Y') ?? '—' }}</span>
                        </flux:table.cell>
                        <flux:table.cell>
                            @if ($latest)
                                <span class="tabular">{{ $latest->batch_no }}</span>
                                <flux:badge size="sm" :color="$latest->stageColor()" inset="top bottom">{{ $latest->stageLabel() }}</flux:badge>
                                <x-done-badge :record="$latest" inset="top bottom" />
                            @else
                                <flux:text>No batch yet</flux:text>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>{{ $workorder->submitted_at->format('d M Y') }}</flux:table.cell>
                        <flux:table.cell sticky align="end" class="sticky-col">
                            <flux:dropdown position="bottom" align="end">
                                <flux:button variant="ghost" size="sm" icon="ellipsis" inset="top bottom" aria-label="Actions for {{ $workorder->workorder_no }}" />
                                <flux:menu>
                                    <flux:menu.item icon="eye" :href="route('vdr.workorders.show', $workorder)" wire:navigate>View details</flux:menu.item>
                                    @if (! $workorder->quotaProblem() && auth()->user()->can('edit-module', 'vdr'))
                                        <flux:menu.item icon="plus" :href="route('vdr.batches.create', $workorder)" wire:navigate>Register batch</flux:menu.item>
                                    @endif
                                    <x-tag-menu :model="'rowTags.'.$workorder->id" :tags="$rowTags[$workorder->id] ?? []" />
                                </flux:menu>
                            </flux:dropdown>
                        </flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="8">
                            <div class="table-empty">
                                <flux:heading>No workorders found</flux:heading>
                                <flux:text>Try a different search or clear the filters.</flux:text>
                                <flux:button size="sm" wire:click="clearFilters">Clear filters</flux:button>
                            </div>
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </flux:card>

    <x-save-view-modal example="Waiting for me" />

    <x-remove-tag-modal type="vdr_workorder" :$tag :total="$this->workorders->total()" />
</div>
