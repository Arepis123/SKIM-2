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
                <div class="card-header-text">
                    <flux:text inline>Change the status of several contractors at once.</flux:text>
                    <x-info about="changing status">
                        <p>Every change is reviewed before it is applied.</p>
                    </x-info>
                </div>
            @else
                <flux:subheading>Every change to contractors' status.</flux:subheading>
            @endcan
        </div>
    </div>

    @if (! $rows)
        {{-- Step 1: choose the changes --}}
        @can('edit-module', 'contractor')
            <flux:tab.group>
                <flux:tabs wire:model="tab">
                    <flux:tab name="change">New Change</flux:tab>
                    <flux:tab name="history">History</flux:tab>
                </flux:tabs>

                {{-- Two ways to the same review: tick contractors, or import a file --}}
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
                            {{ $mode === 'import' ? 'Each row of the file has its own status and reason.' : 'Same status and reason for every contractor you tick.' }}
                        </flux:text>
                    </div>

                    @if ($mode === 'import')
                        {{-- Upload a CSV or Excel file with one row per contractor --}}
                        <flux:card size="sm">
                            <form wire:submit="reviewImport" class="flex flex-col gap-4">
                                <div class="card-header flex-wrap">
                                    <div class="min-w-0 flex-1 basis-64">
                                        <flux:heading>Import from Excel or CSV</flux:heading>
                                        <div class="card-header-text">
                                            <flux:text inline>One row per contractor, up to {{ \App\Livewire\Contractors\ChangeStatus::MAX_ROWS }}. The template has the headings.</flux:text>
                                            <x-info about="the file">
                                                <p>The first row has the headings CLAB ID, Company name, Status and Reason.</p>
                                                <p>Status is {{ \Illuminate\Support\Arr::join(array_column($statuses, 'label'), ', ', ' or ') }}.</p>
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

                                <div class="flex justify-end">
                                    <flux:button type="submit" variant="primary" :disabled="! $file">Review changes</flux:button>
                                </div>
                            </form>
                        </flux:card>
                    @else
                        {{-- Tick contractors, then give one new status and reason for all of them --}}
                        <flux:card size="sm" class="table-card">
                            <div class="card-header flex-wrap">
                                <div class="min-w-0 flex-1 basis-64">
                                    <flux:heading>Contractors</flux:heading>
                                    @if ($selected)
                                        <flux:text class="card-header-text">
                                            {{ count($selected) }} selected.
                                            <flux:link as="button" wire:click="clearSelection" variant="subtle">Clear selection</flux:link>
                                        </flux:text>
                                    @else
                                        <div class="card-header-text">
                                            <flux:text inline>Tick the contractors to change.</flux:text>
                                            <x-info about="ticking contractors">
                                                <p>Your ticks are kept when you search or change page.</p>
                                            </x-info>
                                        </div>
                                    @endif
                                </div>

                                <div class="flex flex-wrap items-center gap-2 max-sm:w-full">
                                    <div class="w-64 max-sm:w-full">
                                        <flux:input size="sm" icon="search" placeholder="Search CLAB ID or company" wire:model.live.debounce.300ms="search" clearable />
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
                                <flux:heading>New status</flux:heading>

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
                                    <flux:button type="submit" variant="primary">
                                        Review {{ count($selected) ?: '' }} {{ Str::plural('change', count($selected) ?: 2) }}
                                    </flux:button>
                                </div>
                            </form>
                        </flux:card>
                    @endif
                </flux:tab.panel>

                <flux:tab.panel name="history" class="tab-panel">
                    @include('livewire.contractors.partials.status-history')
                </flux:tab.panel>
            </flux:tab.group>
        @else
            {{-- View only: the history, with no tabs to choose from --}}
            @include('livewire.contractors.partials.status-history')
        @endcan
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
