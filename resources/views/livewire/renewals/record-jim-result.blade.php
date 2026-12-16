{{-- Renewal > PLKS renewal > Record JIM result: each worker's new permit date, or that JIM did not renew it --}}
<div class="list-page">
    @php
        $contractor = $renewal->contractor;
        $workers = $renewal->workers;
        $backUrl = route('renewals.show', $renewal);
    @endphp

    <x-breadcrumbs :items="[
        ['label' => 'Renewal'],
        ['label' => 'PLKS renewal', 'href' => route('renewals.index')],
        ['label' => 'Renewal details', 'href' => $backUrl],
        ['label' => 'Record JIM result'],
    ]" />

    <div>
        <flux:heading size="xl" level="1">Record JIM result</flux:heading>
        <div class="identity-line">
            <flux:text variant="strong">{{ $renewal->workorder_no }}</flux:text>
            <flux:text class="identity-sep" aria-hidden="true">·</flux:text>
            <flux:text variant="strong">{{ $contractor->name }}</flux:text>
            <flux:badge size="sm" :color="$renewal->isSpecialPass() ? 'orange' : 'zinc'">{{ $renewal->workorderTypeLabel() }}</flux:badge>
            @if ($renewal->isFromEclab())
                <flux:badge size="sm" color="indigo" icon="globe">{{ $renewal->eclab_no }}</flux:badge>
            @endif
        </div>
    </div>

    <form wire:submit="submit" class="application-form">
        <flux:card size="sm">
            <flux:heading>Result from JIM</flux:heading>
            <flux:text class="card-header-text">Submitted to JIM on {{ $renewal->jim_submitted_at?->format('d M Y') ?? '—' }}.</flux:text>

            <div class="form-grid card-form">
                <flux:date-picker wire:model="actionDate" label="Date received from JIM" :max="today()->toDateString()" :min="$renewal->jim_submitted_at?->toDateString()" />
                <flux:input wire:model="actionNote" label="Ref. no." badge="Optional" />
            </div>
        </flux:card>

        <flux:card size="sm" class="table-card">
            <div class="card-header">
                <div>
                    <flux:heading>Workers</flux:heading>
                    <flux:text class="card-header-text">
                        {{ $workers->count() }} {{ str('worker')->plural($workers->count()) }}. For each, the new permit date, or that JIM did not renew it.
                        A renewed permit{{ $workers->whereNotNull('new_passport_no')->isNotEmpty() ? ' and the new passport' : '' }} is saved on the worker's record.
                    </flux:text>
                </div>
            </div>

            <flux:error name="outcomes" class="worker-error" />

            <flux:table bleed container:class="directors-table" class="table-compact">
                <flux:table.columns>
                    <flux:table.column>Worker</flux:table.column>
                    <flux:table.column>Passport no.</flux:table.column>
                    <flux:table.column>Last permit date</flux:table.column>
                    <flux:table.column>JIM result</flux:table.column>
                    <flux:table.column>New permit date, or reason</flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @foreach ($workers as $worker)
                        <flux:table.row :key="'result-'.$worker->id">
                            <flux:table.cell variant="strong">{{ $worker->name }}</flux:table.cell>
                            <flux:table.cell>{{ $worker->new_passport_no ?? $worker->passport_no }}</flux:table.cell>
                            <flux:table.cell>{{ $worker->permit_expires_at?->format('d M Y') ?? 'Not on record' }}</flux:table.cell>
                            <flux:table.cell class="stage-date-cell">
                                <flux:select wire:model.live="outcomes.{{ $worker->id }}" size="sm" :aria-label="'JIM result for '.$worker->name">
                                    @foreach (\App\Models\PermitRenewalWorker::OUTCOMES as $key => $outcome)
                                        <flux:select.option :value="$key">{{ $outcome['label'] }}</flux:select.option>
                                    @endforeach
                                </flux:select>
                                <flux:error name="outcomes.{{ $worker->id }}" />
                            </flux:table.cell>
                            <flux:table.cell class="stage-entry-cell">
                                @if (($outcomes[$worker->id] ?? 'renewed') === 'renewed')
                                    <flux:date-picker wire:model="permitExpiry.{{ $worker->id }}" size="sm" :aria-label="'New permit date for '.$worker->name" />
                                    <flux:error name="permitExpiry.{{ $worker->id }}" />
                                @else
                                    <flux:input wire:model="outcomeNotes.{{ $worker->id }}" size="sm" placeholder="Why it was not renewed" :aria-label="'Why the permit of '.$worker->name.' was not renewed'" />
                                    <flux:error name="outcomeNotes.{{ $worker->id }}" />
                                @endif
                            </flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        </flux:card>

        <div class="settings-actions">
            <flux:button variant="ghost" :href="$backUrl" wire:navigate>Cancel</flux:button>
            <flux:button type="submit" variant="primary" icon="stamp">Record JIM result</flux:button>
        </div>
    </form>
</div>
