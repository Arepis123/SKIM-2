{{-- A new green card payment request, PLKS or outsource, or any for VDR: the applications (VDR: batches) with workers
     waiting for it, a card each with its own tick-all, as staff ask for several at once (the user, 30 Dec 2026).
     $applications: Create::shownApplications(); $varies: an amount box for each worker ticked ($tickedIds) --}}
@php
    $total = count($this->groups);
    $fomema = in_array($purpose, \App\Models\PaymentRequest::FOMEMA_PURPOSES, true);
    // The date they wait since, and who recorded it where that is kept
    [$sinceLabel, $since] = match (true) {
        $vdr && $fomema => ['Arrived', 'entry_date'],
        $vdr && $purpose === 'lanjutan' => ['Submitted to JIM', 'jim_submitted_at'],
        $vdr => ['Received from JIM', 'plks_printed_at'],
        $kind === 'plks' => ['Received from JIM', \App\Models\PermitRenewalWorker::RESULT_STAGE.'_at'],
        default => ['ePass received', \App\Models\OutsourceRenewalWorker::RESULT_STAGE.'_at'],
    };
    $by = $vdr ? null : str_replace('_at', '_by', $since);
@endphp
<div class="contractor-cards">
    <div class="card-header">
        <div>
            <flux:heading>{{ $vdr ? 'VDR batches' : 'Applications' }}</flux:heading>
            <flux:text class="card-header-text">{{ match (true) {
                $purpose === 'fomema_appeal' => 'Tick the workers FOMEMA found unfit.',
                $fomema => 'Workers who have arrived, FOMEMA not requested yet.',
                $purpose === 'lanjutan' => 'Submitted to JIM, PLKS payment not requested yet.',
                $vdr => 'PLKS received, green card not paid yet: tick every batch to pay CIDB for.',
                default => 'Permits renewed, green card not paid yet: tick every application to pay CIDB for.',
            } }}</flux:text>
        </div>
        @if ($total > 1)
            <flux:input wire:model.live.debounce.300ms="search" size="sm" icon="search" :placeholder="$vdr ? 'Search batches or workers' : 'Search applications or workers'" clearable class="worker-search" :aria-label="$vdr ? 'Search the batches' : 'Search the applications'" />
        @endif
    </div>
    <flux:error name="ticks" class="worker-error" />
    <flux:error name="ticks.*.*" class="worker-error" />

    @forelse ($applications as $key => $application)
        <flux:card size="sm" class="table-card" wire:key="application-{{ $kind }}-{{ $purpose }}-{{ $key }}">
            <flux:checkbox.group wire:model.live="ticks.{{ $key }}">
                <div class="card-header contractor-card-header">
                    <div>
                        <flux:field variant="inline">
                            <flux:checkbox.all />
                            <flux:label>{{ $application['name'] }} <span class="beside-name">{{ $application['workers']->count() }} {{ str('worker')->plural($application['workers']->count()) }}</span></flux:label>
                        </flux:field>
                        <flux:text size="sm" class="card-header-text">
                            @if ($vdr)
                                Batch <flux:link :href="route('vdr.batches.show', $application['renewal'])" target="_blank">{{ $application['renewal']->batch_no }}</flux:link>
                                · Workorder {{ $application['renewal']->workorder->workorder_no }} · {{ $application['renewal']->workorder->workerTypeLabel() }}
                                · {{ $application['renewal']->receipt_no ? "Official receipt {$application['renewal']->receipt_no}" : 'No official receipt yet' }}
                            @else
                                Workorder <flux:link :href="route($kind === 'plks' ? 'renewals.show' : 'outsource-renewals.show', $application['renewal'])" target="_blank">{{ $application['renewal']->workorder_no }}</flux:link>
                            @endif
                        </flux:text>
                    </div>
                </div>

                <flux:table bleed container:class="directors-table" class="table-compact">
                    <flux:table.columns>
                        <flux:table.column class="check-col"><span class="sr-only">Ticked</span></flux:table.column>
                        <flux:table.column>Worker</flux:table.column>
                        <flux:table.column>Passport no.</flux:table.column>
                        <flux:table.column>{{ $vdr ? 'Nationality' : 'New passport no.' }}</flux:table.column>
                        @if ($kind === 'outsource')
                            <flux:table.column>Contractor</flux:table.column>
                        @endif
                        <flux:table.column>{{ $sinceLabel }}</flux:table.column>
                        @if ($vdr && $fomema)
                            <flux:table.column>Status</flux:table.column>
                        @endif
                        @if ($varies)
                            <flux:table.column>Amount (RM)</flux:table.column>
                        @endif
                    </flux:table.columns>

                    <flux:table.rows>
                        @foreach ($application['workers'] as $worker)
                            <flux:table.row :key="'application-'.$worker->id">
                                <flux:table.cell class="check-col">
                                    <flux:checkbox :value="(string) $worker->id" :aria-label="'Tick '.$worker->name" />
                                </flux:table.cell>
                                <flux:table.cell variant="strong">{{ $worker->name }}</flux:table.cell>
                                <flux:table.cell>{{ $worker->passport_no }}</flux:table.cell>
                                <flux:table.cell>{{ ($vdr ? $worker->nationality : $worker->new_passport_no) ?? '—' }}</flux:table.cell>
                                @if ($kind === 'outsource')
                                    <flux:table.cell class="cell-name">{{ $worker->contractorName() }}</flux:table.cell>
                                @endif
                                <flux:table.cell>{{ implode(' · ', array_filter([$worker->{$since}?->format('d M Y'), $by ? $worker->{$by} : null])) ?: '—' }}</flux:table.cell>
                                @if ($vdr && $fomema)
                                    @php $standing = $worker->standing($application['renewal']); @endphp
                                    <flux:table.cell>
                                        <flux:badge size="sm" :color="$standing['color']" inset="top bottom">{{ $standing['label'] }}</flux:badge>
                                    </flux:table.cell>
                                @endif
                                @if ($varies)
                                    <flux:table.cell class="appeal-amount-cell">
                                        @include('livewire.payment-requests.partials.amount-box', ['id' => $worker->id])
                                    </flux:table.cell>
                                @endif
                            </flux:table.row>
                        @endforeach
                    </flux:table.rows>
                </flux:table>
            </flux:checkbox.group>
        </flux:card>
    @empty
        <flux:card size="sm">
            <flux:text>No {{ $vdr ? 'batch' : 'application' }} found. Try a different search.</flux:text>
        </flux:card>
    @endforelse

    @if (trim($search) === '' && count($applications) < $total)
        <flux:text size="sm">{{ count($applications) }} of {{ $total }} {{ $vdr ? 'batches' : 'applications' }} shown: search to find the others.</flux:text>
    @endif
</div>
