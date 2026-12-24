{{-- Labour > Change Status: bulk worker substatus change, same layout as Contractor > Change Status --}}
@php
    $statuses = \App\Models\Worker::STATUSES;
    // Configuration > Labour > Substatuses, hidden ones too: substatus => active or inactive
    $substatusGroups = \App\Support\OptionLists::groups('substatuses');
@endphp

<div class="list-page">
    <x-breadcrumbs :items="[
        ['label' => 'Labour'],
        ['label' => 'Change Status', 'href' => route('labour.change-status')],
    ]" />

    <div class="list-header">
        <div>
            <flux:heading size="xl" level="1">Change Status</flux:heading>
            @can('edit-module', 'labour')
                <flux:subheading>Change the substatus of several workers at once; their status (Active or Inactive) follows. Every change is reviewed before it is applied.</flux:subheading>
            @else
                <flux:subheading>Every change to workers' substatus, with the reason and who made it.</flux:subheading>
            @endcan
        </div>
    </div>

    @if (! $rows)
        {{-- Step 1: choose the changes --}}
        <flux:tab.group>
            <flux:tabs wire:model="mode">
                <flux:tab name="history">History</flux:tab>
                @can('edit-module', 'labour')
                    <flux:tab name="select">Select Workers</flux:tab>
                    <flux:tab name="import">Import File</flux:tab>
                @endcan
            </flux:tabs>

            {{-- Every worker's status changes: made here, by a PLKS renewal, or by a local transfer back to CLAB --}}
            <flux:tab.panel name="history" class="tab-panel">
                <div class="filter-area">
                    <div class="list-filters">
                        <flux:input
                            wire:model.live.debounce.300ms="historySearch"
                            icon="search"
                            placeholder="Search passport no., worker, reason or who changed it..."
                            clearable
                            class="list-search"
                        />

                        <flux:select wire:model.live="historySubstatus" variant="listbox" placeholder="Any new substatus" class="list-status" searchable clearable>
                            @foreach (array_keys($substatusGroups) as $substatus)
                                <flux:select.option :value="$substatus">{{ $substatus }}</flux:select.option>
                            @endforeach
                        </flux:select>

                        @if ($historySearch !== '' || $historySubstatus !== '')
                            <flux:button variant="filled" wire:click="clearHistoryFilters">Clear filters</flux:button>
                        @endif
                    </div>
                </div>

                <flux:card size="sm" class="table-card">
                    <div class="card-header">
                        <div>
                            <flux:heading>Status history</flux:heading>
                            <flux:text class="card-header-text">Every change to a worker's status, newest first, with the reason and who made it.</flux:text>
                        </div>
                    </div>

                    <flux:table :paginate="$this->history" bleed container:class="directors-table" class="table-compact">
                        <flux:table.columns>
                            @foreach (['date' => 'Date', 'passport' => 'Passport no.', 'worker' => 'Worker', 'from' => 'From', 'to' => 'To', 'reason' => 'Reason', 'changed_by' => 'Changed by'] as $column => $heading)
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
                                        @if ($change->worker)
                                            <flux:link :href="route('labour.workers.show', $change->worker)" wire:navigate>{{ $change->worker->passport_no }}</flux:link>
                                        @else
                                            —
                                        @endif
                                    </flux:table.cell>
                                    <flux:table.cell variant="strong" class="cell-wrap">{{ $change->worker?->name ?? '—' }}</flux:table.cell>
                                    <flux:table.cell>
                                        @if ($change->from_substatus)
                                            <flux:badge size="sm" :color="$statuses[$change->from_status]['color'] ?? 'zinc'" inset="top bottom">{{ $change->from_substatus }}</flux:badge>
                                        @else
                                            —
                                        @endif
                                    </flux:table.cell>
                                    <flux:table.cell>
                                        <flux:badge size="sm" :color="$statuses[$change->to_status]['color'] ?? 'zinc'" inset="top bottom">{{ $change->to_substatus }}</flux:badge>
                                    </flux:table.cell>
                                    <flux:table.cell class="cell-wrap">{{ $change->reason }}</flux:table.cell>
                                    <flux:table.cell>{{ $change->changed_by }}</flux:table.cell>
                                </flux:table.row>
                            @empty
                                <flux:table.row>
                                    <flux:table.cell colspan="7">
                                        <div class="table-empty">
                                            @if ($historySearch !== '' || $historySubstatus !== '')
                                                <flux:heading>No status changes match</flux:heading>
                                                <flux:text>Try another passport no., worker, reason, name or substatus.</flux:text>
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

            @can('edit-module', 'labour')
                {{-- Tick workers, then give one new substatus and reason for all of them --}}
                <flux:tab.panel name="select" class="tab-panel">
                    <flux:card size="sm" class="table-card">
                        <div class="card-header">
                            <div>
                                <flux:heading>Workers</flux:heading>
                                <flux:text class="card-header-text">
                                    @if ($selected)
                                        {{ count($selected) }} selected.
                                        <flux:link as="button" wire:click="clearSelection" variant="subtle">Clear selection</flux:link>
                                    @else
                                        Tick the workers to change. Your ticks are kept when you search or change page.
                                    @endif
                                </flux:text>
                                @if ($reportDue)
                                    <flux:text class="card-header-text">
                                        Active workers whose permit expired {{ \App\Models\Worker::POLICE_REPORT_AFTER_MONTHS }} months ago or more: lodge a police report for them, then set them to Runaway.
                                    </flux:text>
                                @elseif ($cancelPermitDue)
                                    <flux:text class="card-header-text">
                                        Runaway workers whose contractor said they are no longer with them, when asked in a PLKS renewal. Once its police report and Cancel Permit fee are in, CLAB cancels the permit at JIM: then set them to {{ \App\Models\Worker::CANCEL_PERMIT_SUBSTATUS }}, with the receipt no. as the reason.
                                    </flux:text>
                                @endif
                            </div>

                            <div class="flex items-center gap-4">
                                <div class="shrink-0 whitespace-nowrap">
                                    <flux:switch wire:model.live="reportDue" label="Police report due" align="left" />
                                </div>
                                <div class="shrink-0 whitespace-nowrap">
                                    <flux:switch wire:model.live="cancelPermitDue" label="Cancel Permit due" align="left" />
                                </div>
                                <div class="w-64">
                                    <flux:input size="sm" icon="search" placeholder="Search name, passport no. or contractor" wire:model.live.debounce.300ms="search" clearable />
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
                            $pageIds = $this->workers->pluck('id')->all();
                            $pageTicked = $pageIds && ! array_diff($pageIds, $selected);
                        @endphp

                        <flux:table :paginate="$this->workers" bleed container:class="directors-table" class="table-compact">
                            <flux:table.columns>
                                <flux:table.column class="w-10">
                                    <flux:checkbox wire:key="tick-page-{{ $pageTicked ? 'on' : 'off' }}" :checked="$pageTicked" wire:click="togglePage" aria-label="Select every worker on this page" />
                                </flux:table.column>
                                <flux:table.column>Passport no.</flux:table.column>
                                <flux:table.column>Worker</flux:table.column>
                                <flux:table.column>Contractor</flux:table.column>
                                <flux:table.column>Status</flux:table.column>
                                <flux:table.column>Substatus</flux:table.column>
                            </flux:table.columns>

                            <flux:table.rows>
                                @forelse ($this->workers as $worker)
                                    <flux:table.row :key="'pick-'.$worker->id" class="hover-row">
                                        <flux:table.cell>
                                            <flux:checkbox wire:key="tick-{{ $worker->id }}-{{ in_array($worker->id, $selected, true) ? 'on' : 'off' }}" :checked="in_array($worker->id, $selected, true)" wire:click="toggle({{ $worker->id }})" aria-label="Select {{ $worker->name }}" />
                                        </flux:table.cell>
                                        <flux:table.cell>{{ $worker->passport_no }}</flux:table.cell>
                                        <flux:table.cell variant="strong">{{ $worker->name }}</flux:table.cell>
                                        <flux:table.cell>{{ $worker->contractor->name }}</flux:table.cell>
                                        <flux:table.cell>
                                            <flux:badge size="sm" :color="$worker->statusColor()" inset="top bottom">{{ $worker->statusLabel() }}</flux:badge>
                                        </flux:table.cell>
                                        <flux:table.cell>
                                            {{ $worker->substatusLabel() }}
                                            @if ($cancelPermitDue && $worker->latestRunawayCheck)
                                                <flux:text size="sm">No longer with them · {{ $worker->latestRunawayCheck->answered_on->format('d M Y') }}</flux:text>
                                            @endif
                                        </flux:table.cell>
                                    </flux:table.row>
                                @empty
                                    <flux:table.row>
                                        <flux:table.cell colspan="6">
                                            <div class="table-empty">
                                                <flux:heading>No workers match</flux:heading>
                                                <flux:text>Try another name, passport no., contractor or status.</flux:text>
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
                                <flux:heading>New substatus</flux:heading>
                                <flux:text class="card-header-text">Applied to every ticked worker, with the same reason. Their status becomes Active or Inactive to match.</flux:text>
                            </div>

                            <div class="max-w-sm">
                                <flux:select wire:model.live="newSubstatus" variant="listbox" placeholder="Choose a substatus" searchable>
                                    @foreach (\App\Support\OptionLists::values('substatuses') as $option)
                                        <flux:select.option :value="$option">{{ $option }} ({{ $statuses[$substatusGroups[$option] ?? 'active']['label'] }})</flux:select.option>
                                    @endforeach
                                </flux:select>
                            </div>

                            <flux:textarea wire:model="reason" label="Reason" rows="2" placeholder="e.g. Did not report to site since 1 Dec; police report made." />

                            {{-- Runaway is not always from a police report: staff say when it is --}}
                            @if ($newSubstatus === \App\Models\Worker::POLICE_REPORT_SUBSTATUS)
                                <flux:checkbox wire:model.live="fromPoliceReport" label="From a police report" description="Tick when CLAB lodged a police report for these workers. The report is then added to each worker's documents." />

                                @if ($fromPoliceReport)
                                    @include('livewire.labour.partials.police-report', ['hint' => "Kept once, and linked in each worker's documents."])
                                @endif
                            @endif

                            @error('selected')
                                <flux:text class="expiry-expired">{{ $message }}</flux:text>
                            @enderror

                            <div class="flex justify-end">
                                <flux:button type="submit" variant="primary">
                                    Review {{ count($selected) ?: '' }} {{ Str::plural('change', count($selected) ?: 2) }}
                                </flux:button>
                            </div>
                        </form>
                    </flux:card>
                </flux:tab.panel>

                {{-- Upload a CSV or Excel file with one row per worker --}}
                <flux:tab.panel name="import" class="tab-panel">
                    <flux:card size="sm">
                        <form wire:submit="reviewImport" class="flex flex-col gap-4">
                            <div class="card-header">
                                <div>
                                    <flux:heading>Import from Excel or CSV</flux:heading>
                                    <flux:text class="card-header-text">
                                        One row per worker, with the headings Passport no., Worker name, Substatus and Reason in the first row.
                                        Substatus is written as in SKIM, e.g. Hired or Runaway. Up to {{ \App\Livewire\Labour\ChangeStatus::MAX_ROWS }} rows.
                                    </flux:text>
                                </div>

                                <flux:button size="sm" wire:click="downloadTemplate">Download template</flux:button>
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

                            {{-- Runaway is not always from a police report: staff say when it is --}}
                            <flux:separator variant="subtle" />
                            <flux:checkbox wire:model.live="fromPoliceReport" label="From a police report" description="Tick when the rows set to Runaway are workers CLAB lodged a police report for. The report is then added to each of their documents." />
                            <flux:error name="fromPoliceReport" />

                            @if ($fromPoliceReport)
                                @include('livewire.labour.partials.police-report', ['hint' => 'Kept once, and linked in the documents of each worker the file sets to Runaway.'])
                            @endif

                            <div class="flex justify-end">
                                <flux:button type="submit" variant="primary" :disabled="! $file">Review changes</flux:button>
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

        <x-callout-stack>
            @if ($applied)
                <div class="approval-callout">
                    <flux:callout variant="success" icon="check">
                        <flux:callout.heading>Status changed for {{ $changed }} {{ Str::plural('worker', $changed) }}</flux:callout.heading>
                        @if (count($rows) - $changed)
                            <flux:callout.text>{{ count($rows) - $changed }} {{ Str::plural('row', count($rows) - $changed) }} not changed; see the reasons below.</flux:callout.text>
                        @endif
                    </flux:callout>
                </div>
            @endif

            {{-- Workers set to Runaway get a link to the police report in their documents --}}
            @if ($this->reportCount && $reportFile)
                <div class="approval-callout">
                    <flux:callout icon="file-text" color="sky"
                        :heading="'Police report '.$reportNo.', '.\Illuminate\Support\Carbon::parse($reportDate)->format('d M Y')"
                        :text="($applied ? 'Added to' : 'Will be added to').' the documents of '.$this->reportCount.' '.Str::plural('worker', $this->reportCount).' set to Runaway. The file is kept once and linked to each of them.'" />
                </div>
            @endif
        </x-callout-stack>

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
                        <flux:button size="sm" variant="primary" wire:click="startOver">Start another change</flux:button>
                    @else
                        <flux:button size="sm" wire:click="startOver">Back</flux:button>
                        <flux:modal.trigger name="confirm-apply">
                            <flux:button size="sm" variant="primary" :disabled="! $ready">Apply {{ $ready }} {{ Str::plural('change', $ready) }}</flux:button>
                        </flux:modal.trigger>
                    @endif
                </div>
            </div>

            <flux:table bleed container:class="directors-table" class="table-compact">
                <flux:table.columns>
                    <flux:table.column>Passport no.</flux:table.column>
                    <flux:table.column>Worker</flux:table.column>
                    <flux:table.column>Contractor</flux:table.column>
                    <flux:table.column>Current substatus</flux:table.column>
                    <flux:table.column>New substatus</flux:table.column>
                    <flux:table.column>Reason</flux:table.column>
                    <flux:table.column>Check</flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @foreach ($rows as $i => $row)
                        <flux:table.row :key="'row-'.$i" class="hover-row">
                            <flux:table.cell>{{ $row['passport_no'] ?: '—' }}</flux:table.cell>
                            <flux:table.cell variant="strong" class="cell-wrap">{{ $row['name'] ?: '—' }}</flux:table.cell>
                            <flux:table.cell class="cell-wrap">
                                @if ($row['contractor_id'])
                                    <flux:link :href="route('contractors.show', ['contractor' => $row['contractor_id'], 'tab' => 'workers'])" target="_blank" variant="ghost">{{ $row['contractor'] }}</flux:link>
                                @else
                                    —
                                @endif
                            </flux:table.cell>
                            <flux:table.cell>{{ $row['current'] ?? '—' }}</flux:table.cell>
                            <flux:table.cell>
                                @if ($row['to'])
                                    @php $toStatus = $substatusGroups[$row['to']] ?? 'active'; @endphp
                                    <div class="flex items-center gap-2">
                                        {{ $row['to'] }}
                                        <flux:badge size="sm" :color="$statuses[$toStatus]['color']" inset="top bottom">{{ $statuses[$toStatus]['label'] }}</flux:badge>
                                    </div>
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
                        Each change is added to the worker's status history with its reason and your name.
                        @if ($problems)
                            The {{ $problems }} {{ Str::plural('row', $problems) }} with problems {{ $problems === 1 ? 'is' : 'are' }} skipped.
                        @endif
                    </flux:text>
                </div>

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="filled">Cancel</flux:button>
                    </flux:modal.close>
                    <flux:button variant="primary" wire:click="applyChanges">Apply changes</flux:button>
                </div>
            </div>
        </flux:modal>
    @endif
</div>
