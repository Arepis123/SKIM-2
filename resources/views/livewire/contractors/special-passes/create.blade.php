{{-- Contractor > Special Pass > New application, or a draft put right, to send again --}}
<div class="list-page">
    @php
        $editing = $this->editing;
        $backUrl = route('contractors.show', [$contractor, 'tab' => 'special-pass']);
    @endphp

    <x-breadcrumbs :items="[
        ['label' => 'Contractor'],
        ['label' => 'All Contractors', 'href' => route('contractors.index')],
        ['label' => 'Contractor Details', 'href' => $backUrl],
        ['label' => $editing ? 'Edit '.$editing->reference_no : 'New Special Pass Application'],
    ]" />

    <div>
        <flux:heading size="xl" level="1">{{ $editing ? 'Edit Special Pass Application '.$editing->reference_no : 'New Special Pass Application' }}</flux:heading>
        <flux:subheading>
            {{ $editing ? 'Put it right, then send it for approval again. It starts again from the first step.' : 'Apply for one or more workers.' }}
            Once approved, each worker's pass is valid for {{ \App\Models\SpecialPassApplication::VALID_DAYS }} days.
        </flux:subheading>
    </div>

    @if ($editing)
        <x-callout-stack>
            <x-approval-callout :request="$editing->approvalRequest" />

            @if ($leftOut)
                <div class="approval-callout">
                    <flux:callout color="amber" icon="triangle-exclamation-point" :heading="count($leftOut) === 1 ? '1 worker can no longer be on it' : count($leftOut).' workers can no longer be on it'"
                        :text="'Left out: '.implode(', ', $leftOut).'.'" />
                </div>
            @endif
        </x-callout-stack>
    @endif

    <form wire:submit="submit" class="application-form">
        {{-- Details --}}
        <flux:card size="sm">
            <flux:heading>Application details</flux:heading>
            <div class="form-grid card-form">
                <flux:field>
                    <flux:label>Company ID</flux:label>
                    <flux:input :value="$contractor->clab_id" variant="filled" readonly />
                </flux:field>
                <flux:field class="span-2">
                    <flux:label>Company name</flux:label>
                    <flux:input :value="$contractor->name" variant="filled" readonly />
                </flux:field>

                <flux:field class="span-2">
                    <flux:label>Reason</flux:label>
                    <flux:autocomplete wire:model="reason" placeholder="Choose or type a reason">
                        @foreach (\App\Support\OptionLists::values('special-pass-reasons') as $option)
                            <flux:autocomplete.item>{{ $option }}</flux:autocomplete.item>
                        @endforeach
                    </flux:autocomplete>
                    <flux:error name="reason" />
                </flux:field>

                <flux:field>
                    <flux:label>Application date</flux:label>
                    <flux:date-picker wire:model="appliedAt" :max="today()->toDateString()" />
                    <flux:error name="appliedAt" />
                </flux:field>
            </div>
        </flux:card>

        {{-- Workers --}}
        <flux:card size="sm" class="table-card">
            <div class="card-header">
                <div>
                    <flux:heading>Workers</flux:heading>
                    <flux:text class="card-header-text">
                        {{ count($workerIds) }} selected. Workers on another application that is a draft, pending or in force can't be added.
                    </flux:text>
                </div>

                <flux:input wire:model.live.debounce.300ms="search" icon="search" size="sm" placeholder="Search workers" clearable class="worker-search" />
            </div>

            <flux:error name="workerIds" class="worker-error" />
            <flux:error name="workerIds.*" class="worker-error" />

            <flux:checkbox.group wire:model.live="workerIds">
                <flux:table bleed container:class="directors-table" class="table-compact">
                    <flux:table.columns>
                        <flux:table.column class="check-col"><flux:checkbox.all aria-label="Select all workers" /></flux:table.column>
                        <flux:table.column>Worker</flux:table.column>
                        <flux:table.column>Passport no.</flux:table.column>
                        <flux:table.column>Nationality</flux:table.column>
                        <flux:table.column>Permit expiry</flux:table.column>
                        <flux:table.column>Special pass</flux:table.column>
                    </flux:table.columns>

                    <flux:table.rows>
                        @forelse ($this->workers as $worker)
                            @php
                                $unavailable = in_array($worker->id, $this->unavailableIds);
                                $tone = \App\Models\Contractor::expiryTone($worker->permit_expires_at);
                            @endphp
                            <flux:table.row :key="'w-'.$worker->id" class="hover-row">
                                <flux:table.cell class="check-col">
                                    <flux:checkbox :value="(string) $worker->id" :disabled="$unavailable" aria-label="Select {{ $worker->name }}" />
                                </flux:table.cell>
                                <flux:table.cell variant="strong">{{ $worker->name }}</flux:table.cell>
                                <flux:table.cell>{{ $worker->passport_no }}</flux:table.cell>
                                <flux:table.cell>{{ $worker->nationality }}</flux:table.cell>
                                <flux:table.cell>
                                    <span @class(['expiry-'.$tone => $tone])>{{ $worker->permit_expires_at?->format('d M Y') ?? '—' }}</span>
                                </flux:table.cell>
                                <flux:table.cell>
                                    @if ($unavailable)
                                        <flux:badge size="sm" color="zinc" inset="top bottom">Already has a pass</flux:badge>
                                    @else
                                        —
                                    @endif
                                </flux:table.cell>
                            </flux:table.row>
                        @empty
                            <flux:table.row>
                                <flux:table.cell colspan="6">
                                    <div class="table-empty">
                                        <flux:heading>No workers found</flux:heading>
                                        <flux:text>{{ $search !== '' ? 'Try a different search.' : 'This contractor has no workers on record.' }}</flux:text>
                                    </div>
                                </flux:table.cell>
                            </flux:table.row>
                        @endforelse
                    </flux:table.rows>
                </flux:table>
            </flux:checkbox.group>
        </flux:card>

        <div class="settings-actions">
            <flux:button variant="filled" :href="$backUrl" wire:navigate>Cancel</flux:button>
            <flux:button type="submit" variant="primary">
                {{ $editing ? 'Send for approval' : 'Submit application' }}{{ count($workerIds) ? ' ('.count($workerIds).')' : '' }}
            </flux:button>
        </div>
    </form>
</div>
