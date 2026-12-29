{{-- VDR > Batch > a stage with an entry for every worker (RecordStage::STAGES): FWCMS, Calling Visa or PLKS --}}
<div class="list-page">
    @php
        $meta = $this->meta;
        $workorder = $batch->workorder;
        $workers = $this->workers;
        $backUrl = $this->batchUrl();
        $noClabQuota = $stage === 'fwcms' && $this->clabQuotas->isEmpty();
    @endphp

    @unless ($fullPage)
        <x-breadcrumbs :items="[
            ['label' => 'VDR'],
            ['label' => 'All VDRs', 'href' => route('vdr.workorders.index')],
            ['label' => 'Workorder Details', 'href' => route('vdr.workorders.show', $workorder)],
            ['label' => 'Batch Details', 'href' => $backUrl],
            ['label' => $meta['title']],
        ]" />
    @endunless

    <div>
        <flux:heading size="xl" level="1">{{ $meta['title'] }}</flux:heading>
        <div class="identity-line">
            <flux:text variant="strong">Batch {{ $batch->batch_no }}</flux:text>
            <flux:text class="identity-sep" aria-hidden="true">·</flux:text>
            <flux:text variant="strong">{{ $workorder->workorder_no }}</flux:text>
            <flux:text class="identity-sep" aria-hidden="true">·</flux:text>
            <flux:text variant="strong">{{ $workorder->contractor->name }}</flux:text>
            <flux:badge size="sm" :color="$workorder->isOutsource() ? 'sky' : null">{{ $workorder->workerTypeLabel() }} workers</flux:badge>
        </div>
    </div>

    <form wire:submit="submit" class="application-form">
        <flux:card size="sm">
            <flux:heading>{{ $meta['heading'] }}</flux:heading>
            <flux:text class="card-header-text">
                @switch ($stage)
                    @case('fwcms')
                        Each worker uses one place in the CLAB quota the batch is submitted under. Only quotas with {{ $workers->count() }} places left for workers from {{ $batch->country }} are listed.
                        @break
                    @case('calling-visa')
                        Record the Calling Visa (CV) receipt of each worker whose CV was printed on this date. Leave the others blank and record them once they are printed. Next, buy their insurance and record who arrives.
                        @break
                    @default
                        Record the permit of each worker whose PLKS was issued on this date; it is saved on their record in Labour. Leave the others blank and record them once they are issued. The batch is complete once no worker is waited for.
                @endswitch
            </flux:text>

            <div class="form-grid card-form">
                @if ($stage === 'fwcms')
                    <flux:field class="span-2">
                        <flux:label>CLAB quota</flux:label>
                        <flux:select wire:model="clabQuotaId" variant="listbox" placeholder="Choose a CLAB quota" :disabled="$noClabQuota">
                            @foreach ($this->clabQuotas as $quota)
                                <flux:select.option :value="$quota->id">{{ $quota->optionLabel() }}</flux:select.option>
                            @endforeach
                        </flux:select>
                        <flux:error name="clabQuotaId" />
                    </flux:field>
                @endif

                <flux:date-picker wire:model="actionDate" :label="$meta['date']" :max="today()->toDateString()" />
            </div>

            @if ($noClabQuota)
                <flux:callout variant="danger" icon="ticket" class="card-form"
                    :heading="'No CLAB quota has '.$workers->count().' places left for workers from '.$batch->country.'.'" text="Add one on the Quota page, then come back." />
            @endif
        </flux:card>

        <flux:card size="sm" class="table-card">
            <div class="card-header">
                <div>
                    <flux:heading>Workers</flux:heading>
                    <flux:text class="card-header-text">
                        {{ $workers->count() }} {{ str('worker')->plural($workers->count()) }}{{ $this->byWorker() ? ' waiting'.($this->recorded ? ', '.$this->recorded.' recorded before' : '') : '' }}.
                        @if ($workers->count() > 1)
                            {{ $this->canShare() ? 'Workers may have the same '.$this->entryName().': fill one in, then copy it to the workers below.' : 'Each '.$this->entryName().' must be different.' }}
                        @endif
                    </flux:text>
                </div>
            </div>

            <flux:error name="entries" class="worker-error" />
            <flux:error name="permitExpiry" class="worker-error" />

            <flux:table bleed container:class="directors-table" class="table-compact">
                <flux:table.columns>
                    <flux:table.column>Worker</flux:table.column>
                    <flux:table.column>Passport no.</flux:table.column>
                    <flux:table.column>Biodata</flux:table.column>
                    <flux:table.column>{{ $meta['entry'] }}</flux:table.column>
                    @if ($stage === 'plks')
                        <flux:table.column>Valid until</flux:table.column>
                    @endif
                </flux:table.columns>

                <flux:table.rows>
                    @foreach ($workers as $worker)
                        <flux:table.row :key="'entry-'.$worker->id">
                            <flux:table.cell variant="strong">{{ $worker->name }}</flux:table.cell>
                            <flux:table.cell>{{ $worker->passport_no }}</flux:table.cell>
                            <flux:table.cell>{{ $worker->biodataTypeLabel() }}</flux:table.cell>
                            <flux:table.cell class="stage-entry-cell">
                                <div class="flex items-center gap-1">
                                    <flux:input wire:model="entries.{{ $worker->id }}" size="sm" :placeholder="$meta['placeholder']" :aria-label="$meta['entry'].' for '.$worker->name" />
                                    @if ($this->canShare() && ! $loop->last)
                                        <flux:button size="sm" variant="ghost" icon="arrow-down" wire:click="copyDown({{ $worker->id }})" tooltip="Copy to the workers below"
                                            :aria-label="'Copy the '.$this->entryName().' of '.$worker->name.' to the workers below'" />
                                    @endif
                                </div>
                                <flux:error name="entries.{{ $worker->id }}" />
                            </flux:table.cell>
                            @if ($stage === 'plks')
                                <flux:table.cell class="stage-date-cell">
                                    <flux:date-picker wire:model="permitExpiry.{{ $worker->id }}" size="sm" :aria-label="'Permit valid until, for '.$worker->name" />
                                    <flux:error name="permitExpiry.{{ $worker->id }}" />
                                </flux:table.cell>
                            @endif
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        </flux:card>

        <div class="settings-actions">
            <flux:button variant="filled" :href="$backUrl" wire:navigate>Cancel</flux:button>
            <flux:button type="submit" variant="primary" :disabled="$noClabQuota">{{ $meta['button'] }}</flux:button>
        </div>
    </form>
</div>
