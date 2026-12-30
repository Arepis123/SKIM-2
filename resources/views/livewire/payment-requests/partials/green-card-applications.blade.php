{{-- A new green card payment request, PLKS or outsource: the applications with workers waiting for it, a card each with
     its own tick-all, as staff ask for several at once (the user, 30 Dec 2026). $applications: Create::shownApplications() --}}
@php
    $total = count($this->groups);
    $received = $kind === 'plks' ? \App\Models\PermitRenewalWorker::RESULT_STAGE : \App\Models\OutsourceRenewalWorker::RESULT_STAGE;
@endphp
<div class="contractor-cards">
    <div class="card-header">
        <div>
            <flux:heading>Applications</flux:heading>
            <flux:text class="card-header-text">Permits renewed, green card not paid yet: tick every application to pay CIDB for.</flux:text>
        </div>
        @if ($total > 1)
            <flux:input wire:model.live.debounce.300ms="search" size="sm" icon="search" placeholder="Search applications or workers" clearable class="worker-search" aria-label="Search the applications" />
        @endif
    </div>
    <flux:error name="ticks" class="worker-error" />
    <flux:error name="ticks.*.*" class="worker-error" />

    @forelse ($applications as $key => $application)
        <flux:card size="sm" class="table-card" wire:key="application-{{ $kind }}-{{ $key }}">
            <flux:checkbox.group wire:model.live="ticks.{{ $key }}">
                <div class="card-header contractor-card-header">
                    <div>
                        <flux:field variant="inline">
                            <flux:checkbox.all />
                            <flux:label>{{ $application['name'] }} <span class="beside-name">{{ $application['workers']->count() }} {{ str('worker')->plural($application['workers']->count()) }}</span></flux:label>
                        </flux:field>
                        <flux:text size="sm" class="card-header-text">
                            Workorder <flux:link :href="route($kind === 'plks' ? 'renewals.show' : 'outsource-renewals.show', $application['renewal'])" target="_blank">{{ $application['renewal']->workorder_no }}</flux:link>
                        </flux:text>
                    </div>
                </div>

                <flux:table bleed container:class="directors-table" class="table-compact">
                    <flux:table.columns>
                        <flux:table.column class="check-col"><span class="sr-only">Ticked</span></flux:table.column>
                        <flux:table.column>Worker</flux:table.column>
                        <flux:table.column>Passport no.</flux:table.column>
                        <flux:table.column>New passport no.</flux:table.column>
                        @if ($kind === 'outsource')
                            <flux:table.column>Contractor</flux:table.column>
                        @endif
                        <flux:table.column>{{ $kind === 'plks' ? 'Received from JIM' : 'ePass received' }}</flux:table.column>
                    </flux:table.columns>

                    <flux:table.rows>
                        @foreach ($application['workers'] as $worker)
                            <flux:table.row :key="'application-'.$worker->id">
                                <flux:table.cell class="check-col">
                                    <flux:checkbox :value="(string) $worker->id" :aria-label="'Tick '.$worker->name" />
                                </flux:table.cell>
                                <flux:table.cell variant="strong">{{ $worker->name }}</flux:table.cell>
                                <flux:table.cell>{{ $worker->passport_no }}</flux:table.cell>
                                <flux:table.cell>{{ $worker->new_passport_no ?? '—' }}</flux:table.cell>
                                @if ($kind === 'outsource')
                                    <flux:table.cell class="cell-name">{{ $worker->contractorName() }}</flux:table.cell>
                                @endif
                                <flux:table.cell>{{ implode(' · ', array_filter([$worker->{$received.'_at'}?->format('d M Y'), $worker->{$received.'_by'}])) ?: '—' }}</flux:table.cell>
                            </flux:table.row>
                        @endforeach
                    </flux:table.rows>
                </flux:table>
            </flux:checkbox.group>
        </flux:card>
    @empty
        <flux:card size="sm">
            <flux:text>No application found. Try a different search.</flux:text>
        </flux:card>
    @endforelse

    @if (trim($search) === '' && count($applications) < $total)
        <flux:text size="sm">{{ count($applications) }} of {{ $total }} applications shown: search to find the others.</flux:text>
    @endif
</div>
