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
                <div class="card-header-text">
                    <flux:text inline>Change the substatus of several workers at once.</flux:text>
                    <x-info about="changing substatus">
                        <p>Their status (Active or Inactive) follows the substatus.</p>
                        <p>Every change is reviewed before it is applied.</p>
                    </x-info>
                </div>
            @else
                <flux:subheading>Every change to workers' substatus.</flux:subheading>
            @endcan
        </div>
    </div>

    @if (! $rows)
        {{-- Step 1: choose the changes --}}
        @can('edit-module', 'labour')
            <flux:tab.group>
                <flux:tabs wire:model="tab">
                    <flux:tab name="change">New Change</flux:tab>
                    <flux:tab name="history">History</flux:tab>
                </flux:tabs>

                {{-- Two ways to the same review: tick workers, or import a file --}}
                <flux:tab.panel name="change" class="tab-panel">
                    <div>
                        <div class="flex flex-wrap items-center gap-3">
                            <flux:heading id="how-to-choose">How to choose</flux:heading>
                            <flux:radio.group wire:model.live="mode" variant="segmented" size="sm" aria-labelledby="how-to-choose">
                                <flux:radio value="select" label="Select from list" />
                                <flux:radio value="import" label="Import a file" />
                            </flux:radio.group>
                        </div>
                        <flux:text class="card-header-text">
                            {{ $mode === 'import' ? 'Each row of the file has its own substatus and reason.' : 'Same substatus and reason for every worker you tick.' }}
                        </flux:text>
                    </div>

                    @if ($mode === 'import')
                        {{-- Upload a CSV or Excel file with one row per worker --}}
                        <flux:card size="sm">
                            <form wire:submit="reviewImport" class="flex flex-col gap-4">
                                <div class="card-header flex-wrap">
                                    <div class="min-w-0 flex-1 basis-64">
                                        <flux:heading>Import from Excel or CSV</flux:heading>
                                        <div class="card-header-text">
                                            <flux:text inline>One row per worker, up to {{ \App\Livewire\Labour\ChangeStatus::MAX_ROWS }}. The template has the headings.</flux:text>
                                            <x-info about="the file">
                                                <p>The first row has the headings Passport no., Worker name, Substatus and Reason.</p>
                                                <p>Substatus is written as in SKIM, e.g. Hired or Runaway.</p>
                                            </x-info>
                                        </div>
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
                                <flux:checkbox wire:model.live="fromPoliceReport" label="From a police report" description="Tick when CLAB lodged one for the rows set to Runaway." />
                                <flux:error name="fromPoliceReport" />

                                @if ($fromPoliceReport)
                                    @include('livewire.labour.partials.police-report')
                                @endif

                                <div class="flex justify-end">
                                    <flux:button type="submit" variant="primary" :disabled="! $file">Review changes</flux:button>
                                </div>
                            </form>
                        </flux:card>
                    @else
                        {{-- Tick workers, then give one new substatus and reason for all of them --}}
                        <flux:card size="sm" class="table-card">
                            <div class="card-header flex-wrap">
                                <div class="min-w-0 flex-1 basis-64">
                                    <flux:heading>Workers</flux:heading>
                                    @if ($selected)
                                        <flux:text class="card-header-text">
                                            {{ count($selected) }} selected.
                                            <flux:link as="button" wire:click="clearSelection" variant="subtle">Clear selection</flux:link>
                                        </flux:text>
                                    @else
                                        <div class="card-header-text">
                                            <flux:text inline>Tick the workers to change.</flux:text>
                                            <x-info about="ticking workers">
                                                <p>Your ticks are kept when you search or change page.</p>
                                            </x-info>
                                        </div>
                                    @endif
                                    @if ($reportDue)
                                        <div class="card-header-text">
                                            <flux:text inline>Lodge a police report, then set them to Runaway.</flux:text>
                                            <x-info about="police reports due">
                                                <p>Active workers whose permit expired {{ \App\Models\Worker::POLICE_REPORT_AFTER_MONTHS }} months ago or more.</p>
                                            </x-info>
                                        </div>
                                    @elseif ($cancelPermitDue)
                                        <div class="card-header-text">
                                            <flux:text inline>Once the permit is cancelled at JIM, set them to {{ \App\Models\Worker::CANCEL_PERMIT_SUBSTATUS }}, with the receipt no. as the reason.</flux:text>
                                            <x-info about="Cancel Permit due">
                                                <p>Runaway workers whose contractor said, when asked in a PLKS renewal, that they are no longer with them.</p>
                                                <p>CLAB cancels the permit once the police report and the Cancel Permit fee are in.</p>
                                            </x-info>
                                        </div>
                                    @endif
                                </div>

                                <div class="flex flex-wrap items-center gap-x-4 gap-y-3 max-sm:w-full">
                                    <div class="shrink-0 whitespace-nowrap">
                                        <flux:switch wire:model.live="reportDue" label="Police report due" align="left" />
                                    </div>
                                    <div class="shrink-0 whitespace-nowrap">
                                        <flux:switch wire:model.live="cancelPermitDue" label="Cancel Permit due" align="left" />
                                    </div>
                                    <div class="w-64 max-sm:w-full">
                                        <flux:input size="sm" icon="search" placeholder="Search name, passport no. or contractor" wire:model.live.debounce.300ms="search" clearable />
                                    </div>
                                    <div class="w-40 max-sm:w-full">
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
                                <flux:heading>New substatus</flux:heading>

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
                                    <flux:checkbox wire:model.live="fromPoliceReport" label="From a police report" description="Tick when CLAB lodged one for these workers." />

                                    @if ($fromPoliceReport)
                                        @include('livewire.labour.partials.police-report')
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
                    @endif
                </flux:tab.panel>

                <flux:tab.panel name="history" class="tab-panel">
                    @include('livewire.labour.partials.status-history')
                </flux:tab.panel>
            </flux:tab.group>
        @else
            {{-- View only: the history, with no tabs to choose from --}}
            @include('livewire.labour.partials.status-history')
        @endcan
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
                        :text="($applied ? 'Added to' : 'Will be added to').' the documents of '.$this->reportCount.' '.Str::plural('worker', $this->reportCount).' set to Runaway.'" />
                </div>
            @endif
        </x-callout-stack>

        <flux:card size="sm" class="table-card">
            <div class="card-header flex-wrap">
                <div class="min-w-0 flex-1 basis-64">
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
                        Recorded in the status history under your name.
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
