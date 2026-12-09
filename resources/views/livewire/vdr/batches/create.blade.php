{{-- VDR > Workorder > Register batch: the batch's details, then its workers from the biodata --}}
<div class="list-page">
    @php $backUrl = route('vdr.workorders.show', $workorder); @endphp

    <x-breadcrumbs :items="[
        ['label' => 'VDR'],
        ['label' => 'All VDRs', 'href' => route('vdr.workorders.index')],
        ['label' => 'Workorder details', 'href' => $backUrl],
        ['label' => 'Register batch'],
    ]" />

    <div>
        <flux:heading size="xl" level="1">Register batch</flux:heading>
        <div class="identity-line">
            <flux:text variant="strong">{{ $workorder->workorder_no }}</flux:text>
            <flux:text class="identity-sep" aria-hidden="true">·</flux:text>
            <flux:text variant="strong">{{ $workorder->contractor->name }}</flux:text>
            <flux:badge size="sm" :color="$workorder->isOutsource() ? 'sky' : null">{{ $workorder->workerTypeLabel() }} workers</flux:badge>
        </div>
    </div>

    <form wire:submit="submit" class="application-form">
        <flux:card size="sm">
            <flux:heading>Batch details</flux:heading>
            <div class="form-grid card-form">
                <flux:select wire:model.live="country" variant="listbox" label="Country" placeholder="Choose the workers' country">
                    @foreach (\App\Models\VdrBiodata::COUNTRIES as $option)
                        <flux:select.option :value="$option">{{ $option }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:date-picker wire:model="submittedAt" label="Submit date" :min="$workorder->submitted_at->toDateString()" :max="today()->toDateString()" />

                <flux:input wire:model="receiptNo" label="Receipt no." badge="Optional" placeholder="e.g. OR109143-KL" />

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
            <flux:text class="card-header-text">Who brought the application from the contractor.</flux:text>
            <div class="form-grid card-form">
                <flux:input wire:model="senderName" label="Name" />

                <flux:input wire:model="senderIcNo" label="IC no." badge="Optional" placeholder="e.g. 800101-14-5678" />

                <flux:input wire:model="senderPhone" label="Phone" />

                <flux:input wire:model="senderEmail" type="email" label="Email" badge="Optional" />
            </div>
        </flux:card>

        {{-- A replacement batch replaces workers who did not turn up. It still uses quota places. --}}
        <flux:card size="sm">
            <flux:switch wire:model.live="isReplacement" label="Replacement batch"
                :description="'Replaces workers who did not turn up (PTM) in an earlier batch. Replacements use quota places too.'.($ptmCount ? ' '.$ptmCount.' '.str('worker')->plural($ptmCount).' did not turn up under this workorder.' : '')" />

            @if ($isReplacement)
                <div class="form-grid card-form">
                    <flux:date-picker wire:model="replacementAt" label="Replacement date" :max="today()->toDateString()" />

                    <flux:input wire:model="replacementReason" label="Reason" placeholder="e.g. Replacing 2 workers who did not turn up in batch 569." class="span-2" />
                </div>
            @endif
        </flux:card>

        <flux:card size="sm" class="table-card">
            @include('livewire.vdr.partials.biodata-picker', ['country' => $this->pickingCountry()])
        </flux:card>

        <div class="settings-actions">
            <flux:button variant="ghost" :href="$backUrl" wire:navigate>Cancel</flux:button>
            <flux:button type="submit" variant="primary" :disabled="(bool) $workorder->quotaProblem()">
                Register batch{{ count($biodataIds) ? ' ('.count($biodataIds).')' : '' }}
            </flux:button>
        </div>
    </form>
</div>
