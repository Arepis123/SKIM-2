{{-- VDR > Workorder > Register batch: the batch's details. Its workers are added on its own page. --}}
<div class="list-page">
    @php $backUrl = route('vdr.workorders.show', $workorder); @endphp

    <x-breadcrumbs :items="[
        ['label' => 'VDR'],
        ['label' => 'All VDRs', 'href' => route('vdr.workorders.index')],
        ['label' => 'Workorder Details', 'href' => $backUrl],
        ['label' => 'Register Batch'],
    ]" />

    <div>
        <flux:heading size="xl" level="1">Register Batch</flux:heading>
        <div class="identity-line">
            <flux:text variant="strong">{{ $workorder->workorder_no }}</flux:text>
            <flux:text class="identity-sep" aria-hidden="true">·</flux:text>
            <flux:text variant="strong">{{ $workorder->contractor->name }}</flux:text>
            <flux:badge size="sm" :color="$workorder->isOutsource() ? 'sky' : null">{{ $workorder->workerTypeLabel() }} workers</flux:badge>
        </div>
    </div>

    <x-callout-stack>
        @error('form')
            <div class="approval-callout">
                <flux:callout variant="danger" icon="circle-exclamation-point" :heading="$message" />
            </div>
        @enderror

        <div class="approval-callout is-info">
            @include('livewire.vdr.partials.quota-places')
        </div>
    </x-callout-stack>

    <form wire:submit="submit" class="application-form">
        <flux:card size="sm">
            <flux:heading>Batch details</flux:heading>
            <flux:text class="card-header-text">Register the batch first. You add its workers next, all from one country.</flux:text>
            <div class="form-grid card-form">
                <flux:select wire:model="country" variant="listbox" label="Country" placeholder="Choose the workers' country">
                    @foreach (\App\Support\VdrBiodata::COUNTRIES as $option)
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
            </div>
        </flux:card>

        <flux:card size="sm">
            <flux:heading>Sender</flux:heading>
            <flux:text class="card-header-text">Who brought the application from the contractor.</flux:text>
            <div class="form-grid sender-grid card-form">
                <flux:input wire:model="senderName" label="Name" />

                <flux:input wire:model="senderIcNo" label="IC no." badge="Optional" placeholder="e.g. 800101-14-5678" />

                <flux:phone wire:model="senderPhone" label="Phone" country="MY" :country-order="['MY']" :countries="\App\Support\PhoneNumber::countries()" />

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

        <div class="settings-actions">
            <flux:button variant="filled" :href="$backUrl" wire:navigate>Cancel</flux:button>
            <flux:button type="submit" variant="primary" :disabled="(bool) $workorder->quotaProblem()">
                Register batch
            </flux:button>
        </div>
    </form>
</div>
