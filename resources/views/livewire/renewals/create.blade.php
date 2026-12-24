{{-- Renewal > PLKS renewal > New: a contractor's counter application, then its Normal workers to renew --}}
<div class="list-page">
    @php $backUrl = route('renewals.index'); @endphp

    <x-breadcrumbs :items="[
        ['label' => 'Renewal'],
        ['label' => 'PLKS Renewal', 'href' => $backUrl],
        ['label' => 'New Renewal'],
    ]" />

    <div>
        <flux:heading size="xl" level="1">New PLKS Renewal</flux:heading>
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
                        <flux:select.input wire:model.live.debounce.300ms="contractorSearch" clearable />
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
            </div>
        </flux:card>

        <flux:card size="sm">
            <flux:heading>Sender</flux:heading>
            <flux:text class="card-header-text">Who brought the application and the passports from the contractor.</flux:text>
            <div class="form-grid sender-grid card-form">
                <flux:input wire:model="senderName" label="Name" />

                <flux:input wire:model="senderIcNo" label="IC no." badge="Optional" placeholder="e.g. 800101-14-5678" />

                <flux:phone wire:model="senderPhone" label="Phone" country="MY" :country-order="['MY']" :countries="\App\Support\PhoneNumber::countries()" />

                <flux:input wire:model="senderEmail" type="email" label="Email" badge="Optional" />
            </div>
        </flux:card>

        {{-- As on the legacy renewal workorder: the documents that came with it, and what the official receipt covers --}}
        <div class="grid gap-4 lg:grid-cols-2">
            <flux:card size="sm">
                <flux:heading>Required documents</flux:heading>
                <flux:text class="card-header-text">Tick what came with the application. It can't be sent for approval until all are received; the rest can be ticked off on the renewal page.</flux:text>
                <div class="card-form">
                    <flux:checkbox.group wire:model="documents">
                        <flux:checkbox.all label="Tick all" class="tick-all" />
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
                        <flux:checkbox.all label="Tick all" class="tick-all" />
                        @foreach (\App\Models\PermitRenewal::FEES as $key => $fee)
                            <x-fee-checkbox :value="$key" :$fee wire:key="fee-{{ $key }}" />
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

        {{-- Workers: the contractor's active Normal workers, the most urgent permit first; its inactive ones after them when asked --}}
        <flux:card size="sm" class="table-card">
            <div class="card-header">
                <div>
                    <flux:heading>Normal workers</flux:heading>
                    @if ($contractor)
                        <div class="card-header-text">
                            <flux:text inline>{{ count($workerIds) }} selected</flux:text>
                            <x-info about="the workers list">
                                <p>{{ $includeInactive ? 'Active workers first, then inactive ones; the most urgent permits first.' : 'The most urgent permits first.' }}</p>
                                <p>A warning doesn't stop the renewal; only a worker already in another renewal can't be picked.</p>
                                <p>One application holds one nationality and one year of renewal group (1–10 or 11–13): workers across them are saved as separate applications.</p>
                            </x-info>
                        </div>
                    @else
                        <flux:text class="card-header-text">Choose the contractor to see its workers.</flux:text>
                    @endif
                </div>

                @if ($contractor)
                    <div class="worker-tools">
                        <flux:checkbox wire:model.live="includeInactive" label="Include inactive workers" />
                        <flux:input wire:model.live.debounce.300ms="search" icon="search" size="sm" placeholder="Search name, passport no. or permit no." clearable class="worker-search worker-search-long" />
                    </div>
                @endif
            </div>

            <flux:error name="workerIds" class="worker-error" />
            <flux:error name="workerIds.*" class="worker-error" />

            {{-- Picked without a date of entry: the year of renewal is not known --}}
            @php $noEntryDate = $contractor ? $this->pickedWithoutEntryDate : collect(); @endphp
            @if ($noEntryDate->isNotEmpty())
                <div class="worker-callout">
                    <flux:callout color="amber" icon="triangle-exclamation-point">
                        <flux:callout.heading>
                            {{ $noEntryDate->count() }} selected {{ str('worker')->plural($noEntryDate->count()) }} {{ $noEntryDate->count() === 1 ? 'has' : 'have' }} no date of entry on record
                        </flux:callout.heading>
                        <flux:callout.text>
                            Their year of renewal and the 13-year limit can't be worked out, so they are saved as an application of their own (Year not known).
                            Key in the date of entry from the passport in Edit worker:
                            @foreach ($noEntryDate as $worker)
                                <flux:link :href="route('labour.workers.edit', ['worker' => $worker, 'section' => 'passport'])" target="_blank" wire:key="no-entry-{{ $worker->id }}">{{ $worker->name }}</flux:link>{{ $loop->last ? '.' : ',' }}
                            @endforeach
                        </flux:callout.text>
                    </flux:callout>
                </div>
            @endif

            @if ($contractor)
                <flux:checkbox.group wire:model.live="workerIds">
                    <flux:table :paginate="$this->workers" bleed container:class="directors-table" class="table-compact">
                        <flux:table.columns>
                            <flux:table.column class="check-col"><flux:checkbox.all aria-label="Select all workers on this page" /></flux:table.column>
                            <flux:table.column>Worker</flux:table.column>
                            <flux:table.column>Passport no.</flux:table.column>
                            <flux:table.column>Nationality</flux:table.column>
                            <flux:table.column>Status</flux:table.column>
                            <flux:table.column>Substatus</flux:table.column>
                            <flux:table.column align="end">Year of renewal</flux:table.column>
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
                                    $passportEndsFirst = \App\Models\PermitRenewal::passportEndsFirst($worker);
                                @endphp
                                <flux:table.row :key="'w-'.$worker->id" class="hover-row">
                                    <flux:table.cell class="check-col">
                                        <flux:checkbox :value="(string) $worker->id" :disabled="(bool) $problem" aria-label="Select {{ $worker->name }}" />
                                    </flux:table.cell>
                                    <flux:table.cell variant="strong">{{ $worker->name }}</flux:table.cell>
                                    <flux:table.cell>{{ $worker->passport_no }}</flux:table.cell>
                                    <flux:table.cell>{{ $worker->nationality }}</flux:table.cell>
                                    <flux:table.cell>
                                        <flux:badge size="sm" :color="$worker->statusColor()" inset="top bottom">{{ $worker->statusLabel() }}</flux:badge>
                                    </flux:table.cell>
                                    <flux:table.cell>{{ $worker->substatusLabel() }}</flux:table.cell>
                                    <flux:table.cell align="end" class="tabular">{{ \App\Models\PermitRenewal::renewalYearFor($worker) ?? '—' }}</flux:table.cell>
                                    <flux:table.cell>
                                        @if ($worker->permit_expires_at)
                                            <span @class(['tabular', 'expiry-expired' => $expired, 'expiry-soon' => ! $expired && $daysLeft < \App\Models\PermitRenewal::COUNTER_WITHIN_DAYS])>{{ $worker->permit_expires_at->format('d M Y') }}</span>
                                            <flux:text size="sm">{{ $expired ? 'Expired '.abs($daysLeft).' '.str('day')->plural(abs($daysLeft)).' ago' : $daysLeft.' '.str('day')->plural($daysLeft).' left' }}</flux:text>
                                        @else
                                            —
                                        @endif
                                    </flux:table.cell>
                                    <flux:table.cell>
                                        @if ($worker->passport_expires_at)
                                            <span @class(['tabular', 'expiry-soon' => $passportEndsFirst])>{{ $worker->passport_expires_at->format('d M Y') }}</span>
                                            @if ($passportEndsFirst)
                                                <flux:text size="sm">Before the new permit</flux:text>
                                            @endif
                                        @else
                                            —
                                        @endif
                                    </flux:table.cell>
                                    {{-- Only what matters before picking: why a worker can't be, or the 13-year limit, and a Special Pass (linked when picked) --}}
                                    <flux:table.cell>
                                        @php $pass = $this->specialPasses->get($worker->id); @endphp
                                        @if ($problem || $warning || $pass)
                                            <div class="flex flex-wrap gap-1">
                                                @if ($problem)
                                                    <flux:badge size="sm" color="zinc" inset="top bottom">{{ $problem }}</flux:badge>
                                                @elseif ($warning)
                                                    <flux:badge size="sm" :color="str_starts_with($warning, 'Past') ? 'red' : 'amber'" inset="top bottom">{{ $warning }}</flux:badge>
                                                @endif
                                                @if ($pass)
                                                    <flux:badge size="sm" :color="$pass->statusColor()" icon="id-card-lanyard" inset="top bottom" title="{{ $pass->application->reference_no }}">Special Pass · {{ $pass->statusLabel() }}</flux:badge>
                                                @endif
                                            </div>
                                        @else
                                            —
                                        @endif
                                    </flux:table.cell>
                                </flux:table.row>
                            @empty
                                <flux:table.row>
                                    <flux:table.cell colspan="10">
                                        <div class="table-empty">
                                            <flux:heading>No workers found</flux:heading>
                                            <flux:text>{{ match (true) { $search !== '' => 'Try a different search.', $includeInactive => 'This contractor has no Normal workers.', default => 'This contractor has no active Normal workers. Tick Include inactive workers to see the others.' } }}</flux:text>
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
            <flux:button type="submit" variant="primary" :disabled="(bool) $contractorProblem">
                Save as draft{{ count($workerIds) ? ' ('.count($workerIds).')' : '' }}
            </flux:button>
        </div>
    </form>

    {{-- Workers of more than one nationality or year of renewal group: one application each, once staff confirm --}}
    <flux:modal name="renewal-split" class="save-view-modal">
        @php $preview = count($workerIds) > 1 ? $this->splitPreview : []; @endphp
        @if (count($preview) > 1)
            <div class="modal-form">
                <div>
                    <flux:heading size="lg">Save as {{ count($preview) }} applications?</flux:heading>
                    <flux:text class="card-header-text">
                        One application holds workers of one nationality and one year of renewal group (1–10 or 11–13). The workers picked are split into {{ count($preview) }} drafts,
                        each with its own workorder no. and the same sender, documents and official receipt.
                    </flux:text>
                </div>

                <div class="split-list">
                    @foreach ($preview as $application)
                        <div wire:key="split-{{ $loop->index }}">
                            <div class="split-list-title">
                                <flux:heading>{{ $application['group'] }}</flux:heading>
                                <flux:badge size="sm" :color="$application['special'] ? 'orange' : 'zinc'" inset="top bottom">{{ $application['type'] }}</flux:badge>
                            </div>
                            <flux:text>{{ count($application['workers']) }} {{ str('worker')->plural(count($application['workers'])) }}: {{ implode(', ', $application['workers']) }}</flux:text>
                        </div>
                    @endforeach
                </div>

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="filled">Go back</flux:button>
                    </flux:modal.close>
                    <flux:button variant="primary" wire:click="submit(true)">Save {{ count($preview) }} drafts</flux:button>
                </div>
            </div>
        @endif
    </flux:modal>
</div>
