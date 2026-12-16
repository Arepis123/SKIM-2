{{-- VDR > Quota > New CLAB quota, or correcting any quota --}}
<div class="list-page">
    @php
        $editing = $this->editing;
        $isClabForm = ! $editing || $editing->isClab();
        $kindLabel = $editing ? \App\Models\VdrQuota::KINDS[$editing->kind]['label'] : 'CLAB';
        $backUrl = route('vdr.quotas.index', $editing && ! $editing->isClab() ? ['kind' => $editing->kind] : []);
    @endphp

    <x-breadcrumbs :items="[
        ['label' => 'VDR'],
        ['label' => 'Quota', 'href' => $backUrl],
        ['label' => $editing ? 'Edit quota' : 'New CLAB quota'],
    ]" />

    <div>
        <flux:heading size="xl" level="1">{{ $editing ? "Edit {$kindLabel} quota {$editing->approval_no}" : 'New CLAB quota' }}</flux:heading>
        <flux:subheading>
            @if (! $editing)
                CLAB's quota approval from KDN. Batches are submitted to FWCMS under it, and each worker uses one place.
            @elseif ($editing->workorder)
                For workorder <flux:link :href="route('vdr.workorders.show', $editing->workorder)" wire:navigate>{{ $editing->workorder->workorder_no }}</flux:link>
                ({{ $editing->workorder->contractor->name }}). {{ $editing->used() }} {{ str('worker')->plural($editing->used()) }} already use it.
            @else
                {{ $editing->used() }} {{ str('worker')->plural($editing->used()) }} already use it.
            @endif
        </flux:subheading>
    </div>

    <form wire:submit="submit" class="application-form">
        <flux:card size="sm">
            <flux:heading>Approval</flux:heading>
            <div class="form-grid card-form">
                <flux:field class="span-2">
                    <flux:label>Approval no.</flux:label>
                    <flux:input wire:model="approvalNo" placeholder="e.g. KDN/20415/QBGD350236" />
                    <flux:error name="approvalNo" />
                </flux:field>
                <flux:input wire:model="approvedCount" type="number" min="1" label="Workers approved" />
                <flux:date-picker wire:model.live="approvedAt" label="Approval date" :max="today()->toDateString()" />
                <flux:date-picker wire:model="expiresAt" label="Expiry date" :min="$approvedAt ?: null" />
            </div>
        </flux:card>

        @if ($isClabForm)
            <flux:card size="sm">
                <flux:heading>Who it is for</flux:heading>
                <flux:text class="card-header-text">A general quota is for any contractor's workers, from one country or any. A case-to-case quota is for one contractor.</flux:text>

                <div class="form-grid card-form">
                    <flux:select wire:model.live="type" variant="listbox" label="Type">
                        @foreach (\App\Models\VdrQuota::CLAB_TYPES as $key => $label)
                            <flux:select.option :value="$key">{{ $label }}</flux:select.option>
                        @endforeach
                    </flux:select>

                    @if ($type === 'case_to_case')
                        <flux:field class="span-2">
                            <flux:label>Contractor</flux:label>
                            <flux:select wire:model="contractorId" variant="combobox" :filter="false" placeholder="Search name or CLAB ID">
                                <x-slot name="input">
                                    <flux:select.input wire:model.live.debounce.300ms="contractorSearch" />
                                </x-slot>

                                @foreach ($this->contractorOptions as $option)
                                    <flux:select.option :value="(string) $option->id" wire:key="quota-contractor-{{ $option->id }}">{{ $option->name }} · {{ $option->clab_id }}</flux:select.option>
                                @endforeach
                            </flux:select>
                            <flux:error name="contractorId" />
                        </flux:field>
                    @else
                        <flux:select wire:model="country" variant="listbox" label="Workers from" placeholder="Any country" clearable>
                            @foreach (\App\Models\VdrBiodata::COUNTRIES as $option)
                                <flux:select.option :value="$option">{{ $option }}</flux:select.option>
                            @endforeach
                        </flux:select>
                    @endif
                </div>
            </flux:card>
        @endif

        <flux:card size="sm">
            <flux:heading>Remarks</flux:heading>
            <div class="form-grid card-form">
                <flux:field class="span-2">
                    <flux:textarea wire:model="remarks" rows="2" placeholder="e.g. For the Johor Bahru projects" aria-label="Remarks" />
                    <flux:error name="remarks" />
                </flux:field>
            </div>
        </flux:card>

        <div class="settings-actions">
            <flux:button variant="ghost" :href="$backUrl" wire:navigate>Cancel</flux:button>
            <flux:button type="submit" variant="primary" :icon="$editing ? 'check' : 'plus'">{{ $editing ? 'Save quota' : 'Add quota' }}</flux:button>
        </div>
    </form>
</div>
