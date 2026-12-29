{{-- VDR > Candidates > Upload: many candidates from a file, each row reviewed before any is added, as Labour > Change Status does --}}
<div class="list-page">
    @php
        $columns = collect(\App\Livewire\Vdr\Candidates\Import::COLUMNS);
        $needed = $columns->where('required', true)->pluck('heading');
        $optional = $columns->where('required', false)->pluck('heading');
    @endphp

    <x-breadcrumbs :items="[
        ['label' => 'VDR'],
        ['label' => 'Candidates', 'href' => route('vdr.candidates.index')],
        ['label' => 'Upload Candidates'],
    ]" />

    <div>
        <flux:heading size="xl" level="1">Upload Candidates</flux:heading>
        <flux:subheading>Add many candidates at once from an Excel or CSV file. Every row is reviewed before any is added.</flux:subheading>
    </div>

    @if (! $rows)
        {{-- Step 1: the file --}}
        <flux:card size="sm">
            <form wire:submit="review" class="flex flex-col gap-4">
                <div class="card-header">
                    <div>
                        <flux:heading>Excel or CSV file</flux:heading>
                        <div class="card-header-text">
                            <flux:text inline>One row per candidate, with the headings in the first row. Up to {{ \App\Livewire\Vdr\Candidates\Import::MAX_ROWS }} rows.</flux:text>
                            <x-info about="the file">
                                <p>Needed: {{ $needed->join(', ', ' and ') }}.</p>
                                <p>If you have them: {{ $optional->join(', ', ' and ') }}.</p>
                                <p>Dates are written day first, as in 31/12/1995.</p>
                                <p>OWN candidates need their contractor's CLAB ID.</p>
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

                <div class="settings-actions">
                    <flux:button variant="filled" :href="route('vdr.candidates.index')" wire:navigate>Cancel</flux:button>
                    <flux:button type="submit" variant="primary" :disabled="! $file">Review candidates</flux:button>
                </div>
            </form>
        </flux:card>
    @else
        {{-- Step 2: review, then add the rows without problems --}}
        @php
            $ready = $this->readyCount;
            $problems = count($rows) - $ready;
        @endphp

        @if ($applied)
            <x-callout-stack>
                <div class="approval-callout">
                    <flux:callout variant="success" icon="check">
                        <flux:callout.heading>{{ $this->counted($ready) }} added</flux:callout.heading>
                        @if ($problems)
                            <flux:callout.text>{{ $problems }} {{ Str::plural('row', $problems) }} not added; see the reasons below.</flux:callout.text>
                        @endif
                    </flux:callout>
                </div>
            </x-callout-stack>
        @endif

        <flux:card size="sm" class="table-card">
            <div class="card-header">
                <div>
                    <flux:heading>{{ $applied ? 'Result' : 'Review candidates' }}</flux:heading>
                    <flux:text class="card-header-text">
                        {{ count($rows) }} {{ Str::plural('row', count($rows)) }}:
                        {{ $ready }} {{ $applied ? 'added' : 'ready' }}{{ $problems ? ', '.$problems.' with '.Str::plural('problem', $problems).' (not added)' : '' }}.
                    </flux:text>
                </div>

                <div class="flex items-center gap-2">
                    @if ($applied)
                        <flux:button size="sm" wire:click="startOver">Upload another file</flux:button>
                        <flux:button size="sm" variant="primary" :href="route('vdr.candidates.index')" wire:navigate>View candidates</flux:button>
                    @else
                        <flux:button size="sm" wire:click="startOver">Back</flux:button>
                        <flux:modal.trigger name="confirm-upload">
                            <flux:button size="sm" variant="primary" :disabled="! $ready">Add {{ $this->counted($ready) }}</flux:button>
                        </flux:modal.trigger>
                    @endif
                </div>
            </div>

            <flux:table bleed container:class="directors-table" class="table-compact">
                <flux:table.columns>
                    <flux:table.column align="end">Row</flux:table.column>
                    <flux:table.column>Candidate</flux:table.column>
                    <flux:table.column>Check</flux:table.column>
                    <flux:table.column>Passport no.</flux:table.column>
                    <flux:table.column>Passport expiry</flux:table.column>
                    <flux:table.column>Date of birth</flux:table.column>
                    <flux:table.column>Country</flux:table.column>
                    <flux:table.column>Biodata</flux:table.column>
                    <flux:table.column>Trade</flux:table.column>
                    <flux:table.column>Recruiter</flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @foreach ($rows as $i => $row)
                        @php $details = $row['details']; @endphp
                        <flux:table.row :key="'row-'.$i" class="hover-row">
                            <flux:table.cell align="end" class="tabular">{{ $row['line'] }}</flux:table.cell>
                            <flux:table.cell variant="strong" class="cell-wrap">{{ $details['name'] ?? '—' }}</flux:table.cell>
                            <flux:table.cell class="cell-wrap">
                                @if ($row['problem'])
                                    <span class="expiry-expired">{{ $row['problem'] }}</span>
                                @else
                                    <flux:badge size="sm" :color="$applied ? 'green' : 'teal'" inset="top bottom">{{ $applied ? 'Added' : 'Ready' }}</flux:badge>
                                    @if ($row['note'])
                                        <flux:text size="sm" class="expiry-soon">{{ $row['note'] }}</flux:text>
                                    @endif
                                @endif
                            </flux:table.cell>
                            <flux:table.cell>{{ $details['passport_no'] ?? '—' }}</flux:table.cell>
                            <flux:table.cell class="tabular">{{ $this->shownDate($details['passport_expires_at']) }}</flux:table.cell>
                            <flux:table.cell class="tabular">{{ $this->shownDate($details['date_of_birth']) }}</flux:table.cell>
                            <flux:table.cell>{{ $details['nationality'] ?? '—' }}</flux:table.cell>
                            <flux:table.cell class="cell-wrap">{{ \App\Models\VdrBiodata::TYPES[$details['type']] ?? $details['type'] ?? '—' }}{{ $row['contractor'] ? ' · '.$row['contractor'] : '' }}</flux:table.cell>
                            <flux:table.cell>{{ $tradeNames[$details['trade']] ?? $details['trade'] ?? '—' }}</flux:table.cell>
                            <flux:table.cell>{{ $row['recruiter'] ?? '—' }}</flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        </flux:card>

        <flux:modal name="confirm-upload" class="save-view-modal">
            <div class="modal-form">
                <div>
                    <flux:heading size="lg">Add {{ $this->counted($ready) }}?</flux:heading>
                    <flux:text class="card-header-text">
                        They can then be picked for a VDR batch.
                        @if ($problems)
                            The {{ $problems }} {{ Str::plural('row', $problems) }} with problems {{ $problems === 1 ? 'is' : 'are' }} skipped.
                        @endif
                    </flux:text>
                </div>

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="filled">Cancel</flux:button>
                    </flux:modal.close>
                    <flux:button variant="primary" wire:click="apply">Add candidates</flux:button>
                </div>
            </div>
        </flux:modal>
    @endif
</div>
