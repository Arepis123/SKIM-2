{{-- Contractor > Change Status: bulk status change, by ticking contractors or importing a file --}}
@php
    $statuses = \App\Models\Contractor::STATUSES;
    $badge = fn (?string $status) => $status ? ['color' => $statuses[$status]['color'] ?? 'zinc', 'label' => $statuses[$status]['label'] ?? ucfirst($status)] : null;
@endphp

<div class="list-page">
    <x-breadcrumbs :items="[
        ['label' => 'Contractor'],
        ['label' => 'Change Status', 'href' => route('contractors.change-status')],
    ]" />

    <div class="list-header">
        <div>
            <flux:heading size="xl" level="1">Change Status</flux:heading>
            @can('edit-module', 'contractor')
                <flux:subheading>Change the status of several contractors at once. Every change is reviewed before it is applied.</flux:subheading>
            @else
                <flux:subheading>Every change to contractors' status, with the reason and who made it.</flux:subheading>
            @endcan
        </div>
    </div>

    @if (! $rows)
        {{-- Step 1: choose the changes --}}
        <flux:tab.group>
            <flux:tabs wire:model="mode">
                <flux:tab name="history">History</flux:tab>
                @can('edit-module', 'contractor')
                    <flux:tab name="select">Select contractors</flux:tab>
                    <flux:tab name="import">Import file</flux:tab>
                @endcan
            </flux:tabs>

            {{-- Every contractor's status changes: made here, by SKIM's daily check, or on registration --}}
            <flux:tab.panel name="history" class="tab-panel">
                <div class="filter-area">
                    <div class="list-filters">
                        <flux:input
                            wire:model.live.debounce.300ms="historySearch"
                            icon="search"
                            placeholder="Search CLAB ID, company, reason or who changed it..."
                            clearable
                            class="list-search"
                        />

                        <flux:select wire:model.live="historyStatus" variant="listbox" placeholder="Any new status" class="list-status" clearable>
                            @foreach ($statuses as $key => $meta)
                                <flux:select.option :value="$key">{{ $meta['label'] }}</flux:select.option>
                            @endforeach
                        </flux:select>

                        @if ($historySearch !== '' || $historyStatus !== '')
                            <flux:button variant="filled" icon="x" wire:click="clearHistoryFilters">Clear filters</flux:button>
                        @endif
                    </div>
                </div>

                <flux:card size="sm" class="table-card">
                    <div class="card-header">
                        <div>
                            <flux:heading>Status history</flux:heading>
                            <flux:text class="card-header-text">Every change to a contractor's status, newest first, with the reason and who made it.</flux:text>
                        </div>
                    </div>

                    <flux:table :paginate="$this->history" bleed container:class="directors-table" class="table-compact">
                        <flux:table.columns>
                            @foreach (['date' => 'Date', 'clab_id' => 'CLAB ID', 'company' => 'Company name', 'from' => 'From', 'to' => 'To', 'reason' => 'Reason', 'changed_by' => 'Changed by'] as $column => $heading)
                                <flux:table.column :sortable="true" :sorted="$historySortBy === $column" :direction="$historySortDirection" wire:click="sortHistory('{{ $column }}')">{{ $heading }}</flux:table.column>
                            @endforeach
                        </flux:table.columns>

                        <flux:table.rows>
                            @forelse ($this->history as $change)
                                <flux:table.row :key="'history-'.$change->id" class="hover-row">
                                    @php
                                        $at = $change->changed_at;
                                        $when = match (true) {
                                            $at->isToday() => $at->format('g:i a'),
                                            $at->isCurrentYear() => $at->format('d M'),
                                            default => $at->format('d M Y'),
                                        };
                                    @endphp
                                    <flux:table.cell class="tabular">
                                        <time datetime="{{ $at->toIso8601String() }}" title="{{ $at->format('d M Y, g:i a') }}">{{ $when }}</time>
                                    </flux:table.cell>
                                    <flux:table.cell>
                                        @if ($change->contractor)
                                            <flux:link :href="route('contractors.show', ['contractor' => $change->contractor, 'tab' => 'status'])" wire:navigate>{{ $change->contractor->clab_id }}</flux:link>
                                        @else
                                            —
                                        @endif
                                    </flux:table.cell>
                                    <flux:table.cell variant="strong" class="cell-wrap">{{ $change->contractor?->name ?? '—' }}</flux:table.cell>
                                    <flux:table.cell>
                                        @if ($change->from_status)
                                            <flux:badge size="sm" :color="$change->color($change->from_status)" inset="top bottom">{{ $change->label($change->from_status) }}</flux:badge>
                                        @else
                                            —
                                        @endif
                                    </flux:table.cell>
                                    <flux:table.cell>
                                        <flux:badge size="sm" :color="$change->color($change->to_status)" inset="top bottom">{{ $change->label($change->to_status) }}</flux:badge>
                                    </flux:table.cell>
                                    <flux:table.cell class="cell-wrap">{{ $change->reason }}</flux:table.cell>
                                    <flux:table.cell>{{ $change->changed_by }}</flux:table.cell>
                                </flux:table.row>
                            @empty
                                <flux:table.row>
                                    <flux:table.cell colspan="7">
                                        <div class="table-empty">
                                            @if ($historySearch !== '' || $historyStatus !== '')
                                                <flux:heading>No status changes match</flux:heading>
                                                <flux:text>Try another CLAB ID, company, reason, name or status.</flux:text>
                                            @else
                                                <flux:heading>No status changes recorded</flux:heading>
                                            @endif
                                        </div>
                                    </flux:table.cell>
                                </flux:table.row>
                            @endforelse
                        </flux:table.rows>
                    </flux:table>
                </flux:card>
            </flux:tab.panel>

            @can('edit-module', 'contractor')
                {{-- Tick contractors, then give one new status and reason for all of them --}}
                <flux:tab.panel name="select" class="tab-panel">
                    <flux:card size="sm" class="table-card">
                        <div class="card-header">
                            <div>
                                <flux:heading>Contractors</flux:heading>
                                <flux:text class="card-header-text">
                                    @if ($selected)
                                        {{ count($selected) }} selected.
                                        <flux:link as="button" wire:click="clearSelection" variant="subtle">Clear selection</flux:link>
                                    @else
                                        Tick the contractors to change. Your ticks are kept when you search or change page.
                                    @endif
                                </flux:text>
                            </div>

                            <div class="flex items-center gap-2">
                                <div class="w-64">
                                    <flux:input size="sm" icon="search" placeholder="Search CLAB ID or company" wire:model.live.debounce.300ms="search" clearable />
                                </div>
                                <div class="w-40">
                                    <flux:select size="sm" variant="listbox" wire:model.live="statusFilter" placeholder="All statuses" clearable>
                                        @foreach ($statuses as $key => $meta)
                                            <flux:select.option :value="$key">{{ $meta['label'] }}</flux:select.option>
                                        @endforeach
                                    </flux:select>
                                </div>
                            </div>
                        </div>

                        @php
                            $pageIds = $this->contractors->pluck('id')->all();
                            $pageTicked = $pageIds && ! array_diff($pageIds, $selected);
                        @endphp

                        <flux:table :paginate="$this->contractors" bleed container:class="directors-table" class="table-compact">
                            <flux:table.columns>
                                <flux:table.column class="w-10">
                                    <flux:checkbox wire:key="tick-page-{{ $pageTicked ? 'on' : 'off' }}" :checked="$pageTicked" wire:click="togglePage" aria-label="Select every contractor on this page" />
                                </flux:table.column>
                                <flux:table.column>CLAB ID</flux:table.column>
                                <flux:table.column>Company name</flux:table.column>
                                <flux:table.column>Current status</flux:table.column>
                                <flux:table.column>Expired permits</flux:table.column>
                            </flux:table.columns>

                            <flux:table.rows>
                                @forelse ($this->contractors as $contractor)
                                    <flux:table.row :key="'pick-'.$contractor->id" class="hover-row">
                                        <flux:table.cell>
                                            <flux:checkbox wire:key="tick-{{ $contractor->id }}-{{ in_array($contractor->id, $selected, true) ? 'on' : 'off' }}" :checked="in_array($contractor->id, $selected, true)" wire:click="toggle({{ $contractor->id }})" aria-label="Select {{ $contractor->name }}" />
                                        </flux:table.cell>
                                        <flux:table.cell>{{ $contractor->clab_id }}</flux:table.cell>
                                        <flux:table.cell variant="strong">{{ $contractor->name }}</flux:table.cell>
                                        <flux:table.cell>
                                            <flux:badge size="sm" :color="$contractor->statusColor()" inset="top bottom">{{ $contractor->statusLabel() }}</flux:badge>
                                        </flux:table.cell>
                                        <flux:table.cell>
                                            @if ($contractor->expired_permits_count)
                                                <span class="expiry-expired">{{ $contractor->expired_permits_count }}</span>
                                            @else
                                                —
                                            @endif
                                        </flux:table.cell>
                                    </flux:table.row>
                                @empty
                                    <flux:table.row>
                                        <flux:table.cell colspan="5">
                                            <div class="table-empty">
                                                <flux:heading>No contractors match</flux:heading>
                                                <flux:text>Try another CLAB ID, company name or status.</flux:text>
                                            </div>
                                        </flux:table.cell>
                                    </flux:table.row>
                                @endforelse
                            </flux:table.rows>
                        </flux:table>
                    </flux:card>

                    <flux:card size="sm" class="mt-4">
                        <form wire:submit="reviewSelection" class="flex flex-col gap-4">
                            <div>
                                <flux:heading>New status</flux:heading>
                                <flux:text class="card-header-text">Applied to every ticked contractor, with the same reason.</flux:text>
                            </div>

                            <flux:radio.group wire:model="newStatus" variant="cards" class="flex-wrap *:min-w-36">
                                @foreach ($statuses as $key => $meta)
                                    <flux:radio :value="$key" :label="$meta['label']" />
                                @endforeach
                            </flux:radio.group>

                            <flux:textarea wire:model="reason" label="Reason" rows="2" placeholder="e.g. Annual return not submitted by the deadline." />

                            @error('selected')
                                <flux:text class="expiry-expired">{{ $message }}</flux:text>
                            @enderror

                            <div class="flex justify-end">
                                <flux:button type="submit" variant="primary" icon:trailing="chevron-right">
                                    Review {{ count($selected) ?: '' }} {{ Str::plural('change', count($selected) ?: 2) }}
                                </flux:button>
                            </div>
                        </form>
                    </flux:card>
                </flux:tab.panel>

                {{-- Upload a CSV or Excel file with one row per contractor --}}
                <flux:tab.panel name="import" class="tab-panel">
                    <flux:card size="sm">
                        <form wire:submit="reviewImport" class="flex flex-col gap-4">
                            <div class="card-header">
                                <div>
                                    <flux:heading>Import from Excel or CSV</flux:heading>
                                    <flux:text class="card-header-text">
                                        One row per contractor, with the headings CLAB ID, Company name, Status and Reason in the first row.
                                        Status is {{ \Illuminate\Support\Arr::join(array_column(\App\Models\Contractor::STATUSES, 'label'), ', ', ' or ') }}. Up to {{ \App\Livewire\Contractors\ChangeStatus::MAX_ROWS }} rows.
                                    </flux:text>
                                </div>

                                <flux:button size="sm" icon="download" wire:click="downloadTemplate">Download template</flux:button>
                            </div>

                            <flux:file-upload wire:model="file" accept=".csv,.xlsx">
                                <flux:file-upload.dropzone heading="Drop the file or click to browse" text="Excel (.xlsx) or CSV, up to 2 MB" with-progress />
                            </flux:file-upload>

                            @if ($file)
                                <flux:file-item :heading="$file->getClientOriginalName()" :size="$file->getSize()">
                                    <x-slot name="actions">
                                        <flux:file-item.remove wire:click="$set('file', null)" />
                                    </x-slot>
                                </flux:file-item>
                            @endif

                            @error('file')
                                <flux:callout variant="danger" icon="circle-exclamation-point" :heading="$message" />
                            @enderror

                            <div class="flex justify-end">
                                <flux:button type="submit" variant="primary" icon:trailing="chevron-right" :disabled="! $file">Review changes</flux:button>
                            </div>
                        </form>
                    </flux:card>
                </flux:tab.panel>
            @endcan
        </flux:tab.group>
    @else
        {{-- Step 2: review, then apply the rows without problems --}}
        @php
            $ready = $this->readyCount;
            $problems = count($rows) - $ready;
            $changed = count(array_filter($rows, fn ($r) => $r['result'] === 'changed'));
        @endphp

        @if ($applied)
            <flux:callout variant="success" icon="check">
                <flux:callout.heading>Status changed for {{ $changed }} {{ Str::plural('contractor', $changed) }}</flux:callout.heading>
                @if (count($rows) - $changed)
                    <flux:callout.text>{{ count($rows) - $changed }} {{ Str::plural('row', count($rows) - $changed) }} not changed; see the reasons below.</flux:callout.text>
                @endif
            </flux:callout>
        @endif

        <flux:card size="sm" class="table-card">
            <div class="card-header">
                <div>
                    <flux:heading>{{ $applied ? 'Result' : 'Review changes' }}</flux:heading>
                    <flux:text class="card-header-text">
                        {{ count($rows) }} {{ Str::plural('row', count($rows)) }}:
                        {{ $ready }} ready{{ $problems ? ', '.$problems.' with '.Str::plural('problem', $problems).' (not changed)' : '' }}.
                    </flux:text>
                </div>

                <div class="flex items-center gap-2">
                    @if ($applied)
                        <flux:button size="sm" variant="primary" icon="refresh-cw" wire:click="startOver">Start another change</flux:button>
                    @else
                        <flux:button size="sm" icon="arrow-left" wire:click="startOver">Back</flux:button>
                        <flux:modal.trigger name="confirm-apply">
                            <flux:button size="sm" variant="primary" icon="check" :disabled="! $ready">Apply {{ $ready }} {{ Str::plural('change', $ready) }}</flux:button>
                        </flux:modal.trigger>
                    @endif
                </div>
            </div>

            <flux:table bleed container:class="directors-table" class="table-compact">
                <flux:table.columns>
                    <flux:table.column>CLAB ID</flux:table.column>
                    <flux:table.column>Company name</flux:table.column>
                    <flux:table.column>Current status</flux:table.column>
                    <flux:table.column>New status</flux:table.column>
                    <flux:table.column>Reason</flux:table.column>
                    <flux:table.column>Check</flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @foreach ($rows as $i => $row)
                        <flux:table.row :key="'row-'.$i" class="hover-row">
                            <flux:table.cell>
                                @if ($row['contractor_id'])
                                    <flux:link :href="route('contractors.show', ['contractor' => $row['contractor_id'], 'tab' => 'status'])" target="_blank">{{ $row['clab_id'] }}</flux:link>
                                @else
                                    {{ $row['clab_id'] ?: '—' }}
                                @endif
                            </flux:table.cell>
                            <flux:table.cell variant="strong" class="cell-wrap">{{ $row['name'] ?: '—' }}</flux:table.cell>
                            <flux:table.cell>
                                @if ($b = $badge($row['current']))
                                    <flux:badge size="sm" :color="$b['color']" inset="top bottom">{{ $b['label'] }}</flux:badge>
                                @else
                                    —
                                @endif
                            </flux:table.cell>
                            <flux:table.cell>
                                @if ($b = $badge($row['to']))
                                    <flux:badge size="sm" :color="$b['color']" inset="top bottom">{{ $b['label'] }}</flux:badge>
                                @else
                                    —
                                @endif
                            </flux:table.cell>
                            <flux:table.cell class="cell-wrap">{{ $row['reason'] ?: '—' }}</flux:table.cell>
                            <flux:table.cell class="cell-wrap">
                                @if ($row['result'] === 'changed')
                                    <flux:badge size="sm" color="green" icon="check" inset="top bottom">Changed</flux:badge>
                                @elseif ($row['problem'])
                                    <span class="expiry-expired">{{ $row['problem'] }}</span>
                                @else
                                    <flux:badge size="sm" color="teal" inset="top bottom">Ready</flux:badge>
                                @endif
                            </flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        </flux:card>

        <flux:modal name="confirm-apply" class="save-view-modal">
            <div class="modal-form">
                <div>
                    <flux:heading size="lg">Apply {{ $ready }} status {{ Str::plural('change', $ready) }}?</flux:heading>
                    <flux:text class="card-header-text">
                        Each change is added to the contractor's status history with its reason and your name.
                        @if ($problems)
                            The {{ $problems }} {{ Str::plural('row', $problems) }} with problems {{ $problems === 1 ? 'is' : 'are' }} skipped.
                        @endif
                    </flux:text>
                </div>

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="ghost">Cancel</flux:button>
                    </flux:modal.close>
                    <flux:button variant="primary" wire:click="applyChanges">Apply changes</flux:button>
                </div>
            </div>
        </flux:modal>
    @endif
</div>
