{{-- VDR > Quota: every quota approval and its balance, one tab per kind (VdrQuota::KINDS) as on the legacy Quota page --}}
<div class="list-page">
    <x-breadcrumbs :items="[
        ['label' => 'VDR'],
        ['label' => 'Quota', 'href' => route('vdr.quotas.index')],
    ]" />

    <div class="list-header">
        <div>
            <flux:heading size="xl" level="1">Quota</flux:heading>
            <flux:subheading>Quota approvals from KDN and their balance. A worker uses a place in their contractor's quota, its 446 approval and the CLAB quota the batch goes to FWCMS under.</flux:subheading>
        </div>

        <flux:button variant="primary" icon="plus" wire:click="startNew">New CLAB quota</flux:button>
    </div>

    @php $stats = $this->stats; @endphp
    <flux:card class="stat-strip">
        <x-stat label="CLAB places left" icon="ticket" color="teal" :value="number_format($stats['clab'])" :href="route('vdr.quotas.index', ['state' => 'open'])">
            In {{ $stats['clabQuotas'] }} valid CLAB {{ str('quota')->plural($stats['clabQuotas']) }}
        </x-stat>

        <x-stat label="Client places left" icon="building" color="blue" :value="number_format($stats['client'])" :href="route('vdr.quotas.index', ['kind' => 'client', 'state' => 'open'])">
            In {{ $stats['clientQuotas'] }} valid client {{ str('quota')->plural($stats['clientQuotas']) }}
        </x-stat>

        <x-stat label="446 places left" icon="house" color="violet" :value="number_format($stats['act446'])" :href="route('vdr.quotas.index', ['kind' => 'act446', 'state' => 'open'])">
            In {{ $stats['act446Quotas'] }} valid 446 {{ str('approval')->plural($stats['act446Quotas']) }}
        </x-stat>

        <x-stat label="Quotas expiring" icon="calendar-clock" color="amber" :value="number_format($stats['expiring'])" :tone="$stats['expiring'] ? 'soon' : null">
            Within {{ \App\Models\VdrQuota::EXPIRING_WITHIN }} days, places unused
        </x-stat>
    </flux:card>

    <div>
        <flux:tabs wire:model.live="kind" scrollable>
            @foreach (\App\Models\VdrQuota::KINDS as $key => $meta)
                <flux:tab :name="$key">
                    {{ $meta['label'] }}
                    <flux:badge size="sm" class="tab-count">{{ $this->kindCounts[$key] ?? 0 }}</flux:badge>
                </flux:tab>
            @endforeach
        </flux:tabs>
        <div class="tab-note">
            <flux:text>{{ \App\Models\VdrQuota::KINDS[$kind]['description'] }}</flux:text>
        </div>
    </div>

    <div class="filter-area">
        <div class="list-filters">
            <flux:input
                wire:model.live.debounce.300ms="search"
                icon="search"
                :placeholder="$kind === 'clab' ? 'Search approval no., remarks or contractor...' : 'Search approval no., workorder no., contractor or CLAB ID...'"
                clearable
                class="list-search"
            />

            <flux:select wire:model.live="state" variant="listbox" placeholder="Any state" class="list-status" clearable>
                @foreach (\App\Models\VdrQuota::STATES as $key => $label)
                    <flux:select.option :value="$key">{{ $label }} ({{ $this->stateCounts[$key] }})</flux:select.option>
                @endforeach
            </flux:select>

            @if ($this->hasFilters())
                <flux:button variant="ghost" icon="x" wire:click="clearFilters">Clear filters</flux:button>
            @endif
        </div>
    </div>

    <flux:card class="table-card">
        <flux:table :paginate="$this->quotas" bleed>
            <flux:table.columns>
                <flux:table.column :sortable="true" :sorted="$sortBy === 'id'" :direction="$sortDirection" wire:click="sort('id')">App ID</flux:table.column>
                <flux:table.column>Approval no.</flux:table.column>
                @if ($kind === 'clab')
                    <flux:table.column>Type</flux:table.column>
                    <flux:table.column>For</flux:table.column>
                @else
                    <flux:table.column>Workorder</flux:table.column>
                    <flux:table.column>Contractor</flux:table.column>
                @endif
                <flux:table.column>Used of initial</flux:table.column>
                <flux:table.column align="end">Balance</flux:table.column>
                <flux:table.column :sortable="true" :sorted="$sortBy === 'approved_at'" :direction="$sortDirection" wire:click="sort('approved_at')">Approved</flux:table.column>
                <flux:table.column :sortable="true" :sorted="$sortBy === 'expires_at'" :direction="$sortDirection" wire:click="sort('expires_at')">Expiry</flux:table.column>
                <flux:table.column sticky class="sticky-col"><span class="sr-only">Actions</span></flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($this->quotas as $quota)
                    @php
                        $used = $quota->used();
                        $contractor = $quota->isClab() ? $quota->contractor : $quota->workorder?->contractor;
                        $tone = $quota->expiryTone();
                    @endphp
                    <flux:table.row :key="$quota->id" class="hover-row">
                        <flux:table.cell class="tabular">{{ $quota->id }}</flux:table.cell>
                        <flux:table.cell class="cell-name">
                            <flux:text variant="strong" class="tabular">{{ $quota->approval_no }}</flux:text>
                            @if ($quota->remarks)
                                <flux:text size="sm">{{ $quota->remarks }}</flux:text>
                            @endif
                        </flux:table.cell>
                        @if ($kind === 'clab')
                            <flux:table.cell>
                                <flux:badge size="sm" :color="$quota->type === 'case_to_case' ? 'violet' : 'zinc'" inset="top bottom">{{ $quota->typeLabel() }}</flux:badge>
                            </flux:table.cell>
                            <flux:table.cell class="cell-name">
                                @if ($contractor)
                                    <flux:link :href="route('contractors.show', $contractor)" variant="ghost" wire:navigate>{{ $contractor->name }}</flux:link>
                                @else
                                    {{ $quota->forWhom() }}
                                @endif
                            </flux:table.cell>
                        @else
                            <flux:table.cell>
                                @if ($quota->workorder)
                                    <flux:link :href="route('vdr.workorders.show', $quota->workorder)" variant="ghost" wire:navigate>{{ $quota->workorder->workorder_no }}</flux:link>
                                @else
                                    —
                                @endif
                            </flux:table.cell>
                            {{-- As the legacy list: the contractor's CLAB no. and its type (CIDB grade) --}}
                            <flux:table.cell class="cell-name">
                                @if ($contractor)
                                    <flux:link :href="route('contractors.show', $contractor)" variant="ghost" wire:navigate>{{ $contractor->name }}</flux:link>
                                    <flux:text size="sm" class="tabular">{{ $contractor->clab_id }} · CIDB {{ $quota->typeLabel() }}</flux:text>
                                @else
                                    —
                                @endif
                            </flux:table.cell>
                        @endif
                        <flux:table.cell>
                            <div class="flex items-center gap-3">
                                <span class="tabular">{{ number_format($used) }} / {{ number_format($quota->approved_count) }}</span>
                                <div class="w-20">
                                    <flux:progress :value="$quota->approved_count ? min(100, round($used / $quota->approved_count * 100)) : 0" />
                                </div>
                            </div>
                        </flux:table.cell>
                        <flux:table.cell align="end" variant="strong" class="tabular">{{ number_format($quota->balance()) }}</flux:table.cell>
                        <flux:table.cell>{{ $quota->approved_at?->format('d M Y') ?? '—' }}</flux:table.cell>
                        <flux:table.cell>
                            <span @class(['expiry-'.$tone => $tone])>{{ $quota->expires_at->format('d M Y') }}</span>
                        </flux:table.cell>
                        <flux:table.cell sticky align="end" class="sticky-col">
                            <flux:dropdown position="bottom" align="end">
                                <flux:button variant="ghost" size="sm" icon="ellipsis" inset="top bottom" aria-label="Actions for {{ $quota->approval_no }}" />
                                <flux:menu>
                                    <flux:menu.item icon="pencil" wire:click="startEdit({{ $quota->id }})">Edit quota</flux:menu.item>
                                    @if ($quota->workorder)
                                        <flux:menu.item icon="eye" :href="route('vdr.workorders.show', $quota->workorder)" wire:navigate>View workorder</flux:menu.item>
                                    @endif
                                </flux:menu>
                            </flux:dropdown>
                        </flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell :colspan="9">
                            <div class="table-empty">
                                <flux:heading>No quotas found</flux:heading>
                                @if ($this->hasFilters())
                                    <flux:text>Try a different search or clear the filters.</flux:text>
                                    <flux:button size="sm" wire:click="clearFilters">Clear filters</flux:button>
                                @elseif ($kind === 'clab')
                                    <flux:text>Add CLAB's quota approvals from KDN to submit batches to FWCMS under them.</flux:text>
                                    <flux:button size="sm" icon="plus" wire:click="startNew">New CLAB quota</flux:button>
                                @else
                                    <flux:text>A contractor's quota and its 446 approval are added with a new workorder.</flux:text>
                                @endif
                            </div>
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </flux:card>

    {{-- A new CLAB quota, or changes to any quota --}}
    @php
        $editing = $this->editing;
        $isClabForm = ! $editing || $editing->isClab();
    @endphp
    <flux:modal name="quota-form" class="w-full max-w-xl">
        <form wire:submit="save" class="modal-form">
            <div>
                <flux:heading size="lg">
                    @if (! $editing)
                        New CLAB quota
                    @else
                        Edit {{ \App\Models\VdrQuota::KINDS[$editing->kind]['label'] }} quota {{ $editing->approval_no }}
                    @endif
                </flux:heading>
                <flux:text class="card-header-text">
                    @if (! $editing)
                        CLAB's quota approval from KDN. Batches are submitted to FWCMS under it, and each worker uses one place.
                    @elseif ($editing->workorder)
                        For workorder {{ $editing->workorder->workorder_no }} ({{ $editing->workorder->contractor->name }}). {{ $editing->used() }} {{ str('worker')->plural($editing->used()) }} already use it.
                    @else
                        {{ $editing->used() }} {{ str('worker')->plural($editing->used()) }} already use it.
                    @endif
                </flux:text>
            </div>

            <div class="modal-fields">
                <flux:input wire:model="approvalNo" label="Approval no." placeholder="e.g. KDN/20415/QBGD350236" />
                <flux:input wire:model="approvedCount" type="number" min="1" label="Workers approved" />

                @if ($isClabForm)
                    <flux:select wire:model.live="type" variant="listbox" label="Type">
                        @foreach (\App\Models\VdrQuota::CLAB_TYPES as $key => $label)
                            <flux:select.option :value="$key">{{ $label }}</flux:select.option>
                        @endforeach
                    </flux:select>

                    @if ($type === 'case_to_case')
                        <flux:select wire:model="contractorId" variant="combobox" :filter="false" label="Contractor" placeholder="Search name or CLAB ID">
                            <x-slot name="input">
                                <flux:select.input wire:model.live.debounce.300ms="contractorSearch" />
                            </x-slot>

                            @foreach ($this->contractorOptions as $option)
                                <flux:select.option :value="(string) $option->id" wire:key="quota-contractor-{{ $option->id }}">{{ $option->name }} · {{ $option->clab_id }}</flux:select.option>
                            @endforeach
                        </flux:select>
                    @else
                        <flux:select wire:model="country" variant="listbox" label="Workers from" placeholder="Any country" clearable>
                            @foreach (\App\Models\VdrBiodata::COUNTRIES as $option)
                                <flux:select.option :value="$option">{{ $option }}</flux:select.option>
                            @endforeach
                        </flux:select>
                    @endif
                @endif

                <flux:date-picker wire:model.live="approvedAt" label="Approval date" :max="today()->toDateString()" />
                <flux:date-picker wire:model="expiresAt" label="Expiry date" :min="$approvedAt ?: null" />
            </div>

            <flux:textarea wire:model="remarks" label="Remarks" rows="2" placeholder="e.g. For the Johor Bahru projects" />

            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="ghost">Cancel</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary">{{ $editing ? 'Save quota' : 'Add quota' }}</flux:button>
            </div>
        </form>
    </flux:modal>
</div>
