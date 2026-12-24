{{-- Local Transfer > New transfer: choose the two contractors, then the workers who move. Or a draft put right, to send again --}}
<div class="list-page">
    @php
        $editing = $this->editing;
        $listUrl = route('local-transfers.index');
        $backUrl = $editing ? route('local-transfers.show', $editing) : $listUrl;
        $lastRequest = $editing?->approvalRequest;
    @endphp

    <x-breadcrumbs :items="[
        ['label' => 'Local Transfer'],
        ['label' => 'All Local Transfers', 'href' => $listUrl],
        ...($editing ? [['label' => $editing->reference_no, 'href' => $backUrl], ['label' => 'Edit']] : [['label' => 'New Transfer']]),
    ]" />

    <div>
        <flux:heading size="xl" level="1">{{ $editing ? 'Edit Local Transfer '.$editing->reference_no : 'New Local Transfer' }}</flux:heading>
        <flux:subheading>
            {{ $editing
                ? 'Put it right, then send it for approval again. It starts again from the first step.'
                : 'Move workers from one contractor to another, or return them to CLAB. It is sent for approval, then staff do the handover.' }}
        </flux:subheading>
    </div>

    @if ($editing)
        <x-callout-stack>
            <x-approval-callout :request="$lastRequest" />

            @if ($leftOut)
                <div class="approval-callout">
                    <flux:callout color="amber" icon="triangle-exclamation-point" :heading="count($leftOut) === 1 ? '1 worker can no longer be transferred' : count($leftOut).' workers can no longer be transferred'"
                        :text="'Left out: '.implode(', ', $leftOut).'.'" />
                </div>
            @endif
        </x-callout-stack>
    @endif

    <form wire:submit="submit" class="application-form">
        {{-- Contractors --}}
        <flux:card size="sm">
            <flux:heading>Transfer details</flux:heading>
            <div class="form-grid card-form">
                <flux:select wire:model.live="fromId" variant="combobox" :filter="false" label="From contractor" placeholder="Search the contractor workers leave">
                    <x-slot name="input">
                        <flux:select.input wire:model.live.debounce.300ms="fromSearch" />
                    </x-slot>

                    @foreach ($this->fromOptions as $option)
                        <flux:select.option :value="(string) $option->id" wire:key="from-{{ $option->id }}">{{ $option->isClab() ? 'CLAB · workers CLAB holds' : $option->name.' · '.$option->clab_id }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:select wire:model.live="toId" wire:key="to-{{ $fromId ?: 'none' }}" variant="combobox" :filter="false" label="To contractor" description:trailing="Only active contractors can take workers." placeholder="Search the contractor workers join">
                    <x-slot name="input">
                        <flux:select.input wire:model.live.debounce.300ms="toSearch" />
                    </x-slot>

                    @foreach ($this->toOptions as $option)
                        <flux:select.option :value="(string) $option->id" wire:key="to-{{ $option->id }}">{{ $option->isClab() ? 'CLAB · return the workers' : $option->name.' · '.$option->clab_id }}</flux:select.option>
                    @endforeach
                </flux:select>

                {{-- Required: Normal workers move for good; Outsource workers go on CLAB's contract (usually a year) and come back to CLAB --}}
                <flux:field class="span-2">
                    <flux:label>Worker type</flux:label>
                    <flux:radio.group wire:model.live="workerType" variant="cards" class="flex-wrap">
                        <flux:radio value="normal" label="Normal" description="The contractor's own workers. They move to the receiving contractor for good." />
                        <flux:radio value="outsource" label="Outsource" description="On CLAB's contract. The receiving contractor gets them on a new contract, pays their salary through e-Salary, and must return them to CLAB." />
                    </flux:radio.group>
                    <flux:error name="workerType" />
                </flux:field>

                <flux:field class="span-2">
                    <flux:label>Reason</flux:label>
                    <flux:textarea wire:model="reason" rows="2" placeholder="e.g. The project at the sending contractor's site has ended; workers are needed at the new site." />
                    <flux:error name="reason" />
                </flux:field>
            </div>

            @if ($problem = \App\Models\LocalTransfer::contractorProblem($this->fromContractor, $this->toContractor))
                <div class="approval-callout">
                    <flux:callout variant="danger" icon="circle-exclamation-point" :heading="$problem" />
                </div>
            @endif
        </flux:card>

        {{-- Workers: the sending contractor's workers of the chosen type --}}
        @php $listing = $this->fromContractor && $workerType; @endphp
        <flux:card size="sm" class="table-card">
            <div class="card-header">
                <div>
                    <flux:heading>{{ $workerType ? \App\Models\Worker::TYPES[$workerType].' workers' : 'Workers' }}</flux:heading>
                    <flux:text class="card-header-text">
                        @if ($listing)
                            {{ count($workerIds) }} selected. Workers already in a transfer can't be added. Workers whose permit has expired, or who are past the 13-year limit, can only be returned to CLAB.
                        @else
                            Choose the contractor to transfer from and the worker type to see the workers.
                        @endif
                    </flux:text>
                </div>

                @if ($listing)
                    <flux:input wire:model.live.debounce.300ms="search" icon="search" size="sm" placeholder="Search workers" clearable class="worker-search" />
                @endif
            </div>

            <flux:error name="workerIds" class="worker-error" />
            <flux:error name="workerIds.*" class="worker-error" />

            @if ($listing)
                <flux:checkbox.group wire:model.live="workerIds">
                    <flux:table bleed container:class="directors-table" class="table-compact">
                        <flux:table.columns>
                            <flux:table.column class="check-col"><flux:checkbox.all aria-label="Select all workers" /></flux:table.column>
                            <flux:table.column>Worker</flux:table.column>
                            <flux:table.column>Passport no.</flux:table.column>
                            <flux:table.column>Nationality</flux:table.column>
                            <flux:table.column>Permit expiry</flux:table.column>
                            <flux:table.column>Availability</flux:table.column>
                        </flux:table.columns>

                        <flux:table.rows>
                            @forelse ($this->workers as $worker)
                                @php
                                    $problem = $this->unavailable[$worker->id] ?? null;
                                    $tone = \App\Models\Contractor::expiryTone($worker->permit_expires_at);
                                @endphp
                                <flux:table.row :key="'w-'.$worker->id" class="hover-row">
                                    <flux:table.cell class="check-col">
                                        <flux:checkbox :value="(string) $worker->id" :disabled="(bool) $problem" aria-label="Select {{ $worker->name }}" />
                                    </flux:table.cell>
                                    <flux:table.cell variant="strong">{{ $worker->name }}</flux:table.cell>
                                    <flux:table.cell>{{ $worker->passport_no }}</flux:table.cell>
                                    <flux:table.cell>{{ $worker->nationality }}</flux:table.cell>
                                    <flux:table.cell>
                                        <span @class(['expiry-'.$tone => $tone])>{{ $worker->permit_expires_at?->format('d M Y') ?? '—' }}</span>
                                    </flux:table.cell>
                                    <flux:table.cell>
                                        @if ($problem)
                                            <flux:badge size="sm" color="zinc" inset="top bottom">{{ $problem }}</flux:badge>
                                        @elseif ($worker->workLimitTone())
                                            <flux:badge size="sm" :color="$worker->workLimitTone() === 'over' ? 'red' : 'amber'" inset="top bottom">13-year limit {{ $worker->workLimitDate()->format('d M Y') }}</flux:badge>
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
                                            <flux:text>{{ $search !== '' ? 'Try a different search.' : 'This contractor has no active '.mb_strtolower(\App\Models\Worker::TYPES[$workerType]).' workers.' }}</flux:text>
                                        </div>
                                    </flux:table.cell>
                                </flux:table.row>
                            @endforelse
                        </flux:table.rows>
                    </flux:table>
                </flux:checkbox.group>
            @endif
        </flux:card>

        <div class="settings-actions">
            <flux:button variant="filled" :href="$backUrl" wire:navigate>Cancel</flux:button>
            <flux:button type="submit" variant="primary">
                {{ $editing ? 'Send for approval' : 'Submit transfer' }}{{ count($workerIds) ? ' ('.count($workerIds).')' : '' }}
            </flux:button>
        </div>
    </form>
</div>
