{{-- Renewal > PLKS renewal > Record JIM result: for each worker with JIM, the new permit date, that JIM did not renew it, or not back yet --}}
<div class="list-page">
    @php
        $contractor = $renewal->contractor;
        $firstSubmitted = $workers->min('jim_submitted_at');
        $lastSubmitted = $workers->max('jim_submitted_at');
        $backUrl = route('renewals.show', $renewal);
        $statuses = \App\Models\Worker::STATUSES;
        // Configuration > Labour > Substatuses: substatus => active or inactive
        $statusGroups = \App\Support\OptionLists::groups('substatuses');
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
            <flux:text class="card-header-text">
                Submitted to JIM {{ match (true) {
                    ! $firstSubmitted => '',
                    $firstSubmitted->isSameDay($lastSubmitted) => 'on '.$firstSubmitted->format('d M Y'),
                    default => 'from '.$firstSubmitted->format('d M Y').' to '.$lastSubmitted->format('d M Y'),
                } }}.
            </flux:text>

            <div class="form-grid card-form">
                <flux:date-picker wire:model="actionDate" label="Date received from JIM" :max="today()->toDateString()" />
                <flux:input wire:model="actionNote" label="Ref. no." badge="Optional" />
            </div>
        </flux:card>

        <flux:card size="sm" class="table-card">
            <div class="card-header">
                <div>
                    <flux:heading>Workers</flux:heading>
                    <div class="card-header-text">
                        <flux:text inline>{{ $workers->count() }} {{ str('worker')->plural($workers->count()) }} with JIM. {{ $workers->count() > 1 ? "Record each one's result." : 'Record their result.' }}</flux:text>
                        <x-info about="recording JIM's result">
                            <p>For each worker: the new permit date, or that JIM did not renew it.</p>
                            <p>A worker not back yet stays with JIM. The others don't wait.</p>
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
                    <flux:table.column>JIM result</flux:table.column>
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
                                <flux:select wire:model.live="outcomes.{{ $worker->id }}" size="sm" :aria-label="'JIM result for '.$worker->name">
                                    @foreach (\App\Livewire\Renewals\RecordJimResult::CHOICES as $key => $label)
                                        <flux:select.option :value="$key">{{ $label }}</flux:select.option>
                                    @endforeach
                                </flux:select>
                                <flux:error name="outcomes.{{ $worker->id }}" />
                            </flux:table.cell>
                            <flux:table.cell class="stage-entry-cell">
                                @if (($outcomes[$worker->id] ?? 'renewed') === 'pending')
                                    <flux:text>Stays with JIM.</flux:text>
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
            <flux:button variant="ghost" :href="$backUrl" wire:navigate>Cancel</flux:button>
            <flux:button type="submit" variant="primary" icon="stamp">Record JIM result</flux:button>
        </div>
    </form>
</div>
