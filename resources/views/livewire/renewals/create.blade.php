{{-- Renewal > PLKS renewal > New: a contractor's counter application, then its Normal workers to renew --}}
<div class="list-page">
    @php $backUrl = route('renewals.index'); @endphp

    <x-breadcrumbs :items="[
        ['label' => 'Renewal'],
        ['label' => 'PLKS renewal', 'href' => $backUrl],
        ['label' => 'New renewal'],
    ]" />

    <div>
        <flux:heading size="xl" level="1">New PLKS renewal</flux:heading>
        <flux:subheading>
            A contractor's application at the counter, with the workers' passports: e-CLAB sends contractors here when it won't renew online, usually when the permit has expired or has fewer than {{ \App\Models\PermitRenewal::COUNTER_WITHIN_DAYS }} days left. Only an expired CLAB membership stops an application.
        </flux:subheading>
    </div>

    <form wire:submit="submit" class="application-form">
        <flux:card size="sm">
            <flux:heading>Application</flux:heading>
            <div class="form-grid card-form">
                <flux:select wire:model.live="contractorId" variant="combobox" :filter="false" label="Contractor" placeholder="Search the contractor by name or CLAB ID" class="span-2">
                    <x-slot name="input">
                        <flux:select.input wire:model.live.debounce.300ms="contractorSearch" />
                    </x-slot>

                    @foreach ($this->contractorOptions as $option)
                        <flux:select.option :value="(string) $option->id" wire:key="contractor-{{ $option->id }}">{{ $option->name }} · {{ $option->clab_id }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:error name="contractorId" class="span-2" />

                {{-- Follows the workers picked below until staff choose it: Special Pass once a permit had expired --}}
                <div class="span-2 flex flex-col gap-3">
                    <flux:radio.group wire:model.live="workorderType" variant="segmented" label="Workorder type"
                        description="Special Pass when a worker's permit had already expired by the date submitted. It follows the workers you pick until you choose it here.">
                        @foreach (\App\Models\PermitRenewal::WORKORDER_TYPES as $key => $label)
                            <flux:radio :value="$key" :label="$label" wire:key="type-{{ $key }}" />
                        @endforeach
                    </flux:radio.group>
                    <flux:error name="workorderType" />
                    @if ($typeWarning = $this->typeWarning)
                        <flux:callout color="amber" icon="triangle-exclamation-point" :text="$typeWarning" />
                    @endif
                </div>

                <flux:date-picker wire:model.live="submittedAt" label="Date submitted" :max="today()->toDateString()" />

                <flux:select wire:model="branch" variant="listbox" label="CLAB branch">
                    @foreach (\App\Models\VdrBatch::BRANCHES as $key => $label)
                        <flux:select.option :value="$key">{{ $label }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:input wire:model="personInCharge" label="Person in charge (CLAB)" />

                <flux:input wire:model="attendingOfficer" label="Attending officer" badge="Optional" />
            </div>
        </flux:card>

        <flux:card size="sm">
            <flux:heading>Sender</flux:heading>
            <flux:text class="card-header-text">Who brought the application and the passports from the contractor.</flux:text>
            <div class="form-grid card-form">
                <flux:input wire:model="senderName" label="Name" />

                <flux:input wire:model="senderIcNo" label="IC no." badge="Optional" placeholder="e.g. 800101-14-5678" />

                <flux:input wire:model="senderPhone" label="Phone" />

                <flux:input wire:model="senderEmail" type="email" label="Email" badge="Optional" />
            </div>
        </flux:card>

        {{-- As on the legacy renewal workorder: the documents that came with it, and what the official receipt covers --}}
        <div class="grid gap-4 lg:grid-cols-2 items-start">
            <flux:card size="sm">
                <flux:heading>Required documents</flux:heading>
                <flux:text class="card-header-text">Tick what came with the application. It can't be sent for approval until all are received; the rest can be ticked off on the renewal page.</flux:text>
                <div class="card-form">
                    <flux:checkbox.group wire:model="documents">
                        @foreach (\App\Models\PermitRenewal::REQUIRED_DOCUMENTS as $key => $label)
                            <flux:checkbox :value="$key" :label="$label" wire:key="doc-{{ $key }}" />
                        @endforeach
                    </flux:checkbox.group>
                </div>
            </flux:card>

            <flux:card size="sm">
                <flux:heading>Payment</flux:heading>
                <flux:text class="card-header-text">Needed before the application is sent for approval.</flux:text>
                <div class="card-form flex flex-col gap-4">
                    <flux:input wire:model="receiptNo" label="Official receipt no." badge="Optional now" placeholder="e.g. OR100001-KL" />

                    <flux:checkbox.group wire:model="fees" label="The receipt covers">
                        @foreach (\App\Models\PermitRenewal::FEES as $key => $fee)
                            <flux:checkbox :value="$key" :label="$fee['label']" :description="$fee['description']" wire:key="fee-{{ $key }}" />
                        @endforeach
                    </flux:checkbox.group>
                </div>
            </flux:card>
        </div>

        @php
            $contractor = $this->contractor;
            $contractorProblem = \App\Models\PermitRenewal::contractorProblem($contractor);
        @endphp
        @if ($contractorProblem)
            <flux:callout variant="danger" icon="circle-exclamation-point" heading="Membership expired" :text="$contractorProblem" />
        @endif

        {{-- Workers: the contractor's active Normal workers, the most urgent permit first --}}
        <flux:card size="sm" class="table-card">
            <div class="card-header">
                <div>
                    <flux:heading>Normal workers</flux:heading>
                    <flux:text class="card-header-text">
                        @if ($contractor)
                            {{ count($workerIds) }} selected. The most urgent permits first. A warning doesn't stop the renewal; only a worker already in another renewal can't be picked.
                        @else
                            Choose the contractor to see its workers.
                        @endif
                    </flux:text>
                </div>

                @if ($contractor)
                    <flux:input wire:model.live.debounce.300ms="search" icon="search" size="sm" placeholder="Search workers" clearable class="worker-search" />
                @endif
            </div>

            <flux:error name="workerIds" class="worker-error" />
            <flux:error name="workerIds.*" class="worker-error" />

            @if ($contractor)
                <flux:checkbox.group wire:model.live="workerIds">
                    <flux:table bleed container:class="directors-table" class="table-compact">
                        <flux:table.columns>
                            <flux:table.column class="check-col"><flux:checkbox.all aria-label="Select all workers" /></flux:table.column>
                            <flux:table.column>Worker</flux:table.column>
                            <flux:table.column>Passport no.</flux:table.column>
                            <flux:table.column>Nationality</flux:table.column>
                            <flux:table.column>Permit expiry</flux:table.column>
                            <flux:table.column>Passport expiry</flux:table.column>
                            <flux:table.column>Notes</flux:table.column>
                        </flux:table.columns>

                        <flux:table.rows>
                            @forelse ($this->workers as $worker)
                                @php
                                    $problem = $this->unavailable[$worker->id] ?? null;
                                    $warning = $problem ? null : \App\Models\PermitRenewal::workerWarning($worker);
                                    $expired = (bool) $worker->permit_expires_at?->lt(today());
                                    $daysLeft = $worker->permit_expires_at ? (int) today()->diffInDays($worker->permit_expires_at, false) : null;
                                @endphp
                                <flux:table.row :key="'w-'.$worker->id" class="hover-row">
                                    <flux:table.cell class="check-col">
                                        <flux:checkbox :value="(string) $worker->id" :disabled="(bool) $problem" aria-label="Select {{ $worker->name }}" />
                                    </flux:table.cell>
                                    <flux:table.cell variant="strong">{{ $worker->name }}</flux:table.cell>
                                    <flux:table.cell>{{ $worker->passport_no }}</flux:table.cell>
                                    <flux:table.cell>{{ $worker->nationality }}</flux:table.cell>
                                    <flux:table.cell>
                                        @if ($worker->permit_expires_at)
                                            <span @class(['tabular', 'expiry-expired' => $expired, 'expiry-soon' => ! $expired && $daysLeft < \App\Models\PermitRenewal::COUNTER_WITHIN_DAYS])>{{ $worker->permit_expires_at->format('d M Y') }}</span>
                                            <flux:text size="sm">{{ $expired ? 'Expired '.abs($daysLeft).' '.str('day')->plural(abs($daysLeft)).' ago' : $daysLeft.' '.str('day')->plural($daysLeft).' left' }}</flux:text>
                                        @else
                                            —
                                        @endif
                                    </flux:table.cell>
                                    <flux:table.cell class="tabular">{{ $worker->passport_expires_at?->format('d M Y') ?? '—' }}</flux:table.cell>
                                    <flux:table.cell>
                                        @if ($problem)
                                            <flux:badge size="sm" color="zinc" inset="top bottom">{{ $problem }}</flux:badge>
                                        @elseif ($warning)
                                            <flux:badge size="sm" :color="str_starts_with($warning, 'Past') ? 'red' : 'amber'" inset="top bottom">{{ $warning }}</flux:badge>
                                        @else
                                            —
                                        @endif
                                    </flux:table.cell>
                                </flux:table.row>
                            @empty
                                <flux:table.row>
                                    <flux:table.cell colspan="7">
                                        <div class="table-empty">
                                            <flux:heading>No workers found</flux:heading>
                                            <flux:text>{{ $search !== '' ? 'Try a different search.' : 'This contractor has no active Normal workers.' }}</flux:text>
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
            <flux:button variant="ghost" :href="$backUrl" wire:navigate>Cancel</flux:button>
            <flux:button type="submit" variant="primary" :disabled="(bool) $contractorProblem">
                Save as draft{{ count($workerIds) ? ' ('.count($workerIds).')' : '' }}
            </flux:button>
        </div>
    </form>
</div>
