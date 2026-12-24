{{-- Renewal > Outsource renewal > Record ePass result: for each worker paid for, the new permit date, that it was not renewed, or not in yet --}}
<div class="list-page">
    @php
        $firstPaid = $workers->min('paid_at');
        $lastPaid = $workers->max('paid_at');
        $backUrl = route('outsource-renewals.show', $renewal);
        $statuses = \App\Models\Worker::STATUSES;
        // Configuration > Labour > Substatuses: substatus => active or inactive
        $statusGroups = \App\Support\OptionLists::groups('substatuses');
    @endphp

    <x-breadcrumbs :items="[
        ['label' => 'Renewal'],
        ['label' => 'Outsource Renewal', 'href' => route('outsource-renewals.index')],
        ['label' => 'Renewal Details', 'href' => $backUrl],
        ['label' => 'Record ePass Result'],
    ]" />

    <div>
        <flux:heading size="xl" level="1">Record ePass Result</flux:heading>
        <div class="identity-line">
            <flux:text variant="strong">{{ $renewal->workorder_no }}</flux:text>
            <flux:text class="identity-sep" aria-hidden="true">·</flux:text>
            <flux:text>{{ $renewal->batchLabel() }}</flux:text>
            <flux:badge size="sm">{{ $renewal->nationality }}</flux:badge>
        </div>
    </div>

    <form wire:submit="submit" class="application-form">
        <flux:card size="sm">
            <flux:heading>Result from Immigration</flux:heading>
            <flux:text class="card-header-text">
                Lanjutan paid {{ match (true) {
                    ! $firstPaid => '',
                    $firstPaid->isSameDay($lastPaid) => 'on '.$firstPaid->format('d M Y'),
                    default => 'from '.$firstPaid->format('d M Y').' to '.$lastPaid->format('d M Y'),
                } }}.
            </flux:text>

            <div class="form-grid card-form">
                <flux:date-picker wire:model="actionDate" label="Date of the result" :max="today()->toDateString()" />
            </div>
        </flux:card>

        <flux:card size="sm" class="table-card">
            <div class="card-header">
                <div>
                    <flux:heading>Workers</flux:heading>
                    <div class="card-header-text">
                        <flux:text inline>{{ $workers->count() }} {{ str('worker')->plural($workers->count()) }} paid for. {{ $workers->count() > 1 ? "Record each one's result." : 'Record their result.' }}</flux:text>
                        <x-info about="recording the ePass result">
                            <p>For each worker: the new permit date on the ePass, or that Immigration did not renew it.</p>
                            <p>A worker whose result is not in yet waits. The others don't wait.</p>
                            <p>A renewed permit{{ $workers->whereNotNull('new_passport_no')->isNotEmpty() ? ' and the new passport' : '' }} is saved on the worker's record, and the worker is Hired.</p>
                            <p>For a permit not renewed, choose the worker's status from now. It starts as what they had before the renewal.</p>
                        </x-info>
                    </div>
                </div>
            </div>

            <flux:error name="outcomes" class="worker-error" />

            <flux:table bleed container:class="directors-table" class="table-compact">
                <flux:table.columns>
                    <flux:table.column>Worker</flux:table.column>
                    <flux:table.column>Passport no.</flux:table.column>
                    <flux:table.column>Passport expiry</flux:table.column>
                    <flux:table.column>Permit expiry</flux:table.column>
                    <flux:table.column>Result</flux:table.column>
                    <flux:table.column>New permit date, or reason</flux:table.column>
                    <flux:table.column>Status from now</flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @foreach ($workers as $worker)
                        <flux:table.row :key="'result-'.$worker->id">
                            <flux:table.cell variant="strong">{{ $worker->name }}</flux:table.cell>
                            <flux:table.cell>{{ $worker->new_passport_no ?? $worker->passport_no }}</flux:table.cell>
                            <flux:table.cell><x-expiry-date :date="$worker->passportExpiry()" /></flux:table.cell>
                            <flux:table.cell><x-expiry-date :date="$worker->permit_expires_at" /></flux:table.cell>
                            <flux:table.cell class="jim-result-cell">
                                <flux:select wire:model.live="outcomes.{{ $worker->id }}" size="sm" :aria-label="'Result for '.$worker->name">
                                    @foreach (\App\Livewire\OutsourceRenewals\RecordEpassResult::CHOICES as $key => $label)
                                        <flux:select.option :value="$key">{{ $label }}</flux:select.option>
                                    @endforeach
                                </flux:select>
                                <flux:error name="outcomes.{{ $worker->id }}" />
                            </flux:table.cell>
                            <flux:table.cell class="stage-entry-cell">
                                @if (($outcomes[$worker->id] ?? 'renewed') === 'pending')
                                    <flux:text>Waits.</flux:text>
                                @elseif (($outcomes[$worker->id] ?? 'renewed') === 'renewed')
                                    <flux:date-picker wire:model="permitExpiry.{{ $worker->id }}" size="sm" :aria-label="'New permit date for '.$worker->name" />
                                    <flux:error name="permitExpiry.{{ $worker->id }}" />
                                @else
                                    <flux:input wire:model="outcomeNotes.{{ $worker->id }}" size="sm" placeholder="Why it was not renewed" :aria-label="'Why the permit of '.$worker->name.' was not renewed'" />
                                    <flux:error name="outcomeNotes.{{ $worker->id }}" />
                                @endif
                            </flux:table.cell>
                            <flux:table.cell class="status-after-cell">
                                @php $labour = $worker->labourWorker; @endphp
                                @if (($outcomes[$worker->id] ?? 'renewed') === 'pending')
                                    <flux:text>—</flux:text>
                                @elseif (($outcomes[$worker->id] ?? 'renewed') === 'renewed')
                                    <flux:text>Active · Hired</flux:text>
                                @elseif ($worker->needsStatusChoice())
                                    <div class="status-after-fields">
                                        <flux:select wire:model.live="substatusAfter.{{ $worker->id }}" variant="listbox" searchable size="sm" placeholder="Substatus" :aria-label="'Substatus from now for '.$worker->name">
                                            @foreach ($worker->substatusChoices() as $option)
                                                <flux:select.option :value="$option">{{ $option }} ({{ $statuses[$statusGroups[$option] ?? 'active']['label'] }})</flux:select.option>
                                            @endforeach
                                        </flux:select>
                                        <flux:select wire:model="statusAfter.{{ $worker->id }}" size="sm" :aria-label="'Status from now for '.$worker->name">
                                            @foreach ($statuses as $key => $status)
                                                <flux:select.option :value="$key">{{ $status['label'] }}</flux:select.option>
                                            @endforeach
                                        </flux:select>
                                    </div>
                                    <flux:error name="substatusAfter.{{ $worker->id }}" />
                                    <flux:error name="statusAfter.{{ $worker->id }}" />
                                @elseif ($labour)
                                    <flux:text>{{ $labour->statusLabel() }} · {{ $labour->substatusLabel() }}</flux:text>
                                    <flux:text size="sm">Stays as it is.</flux:text>
                                @else
                                    <flux:text>—</flux:text>
                                @endif
                            </flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        </flux:card>

        <div class="settings-actions">
            <flux:button variant="filled" :href="$backUrl" wire:navigate>Cancel</flux:button>
            <flux:button type="submit" variant="primary">Record ePass result</flux:button>
        </div>
    </form>
</div>
