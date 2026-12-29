{{-- VDR > Batch > Add worker, or a worker's details changed while the batch is a draft --}}
<div class="list-page">
    @php
        $editing = $this->editing;
        $workorder = $batch->workorder;
        $backUrl = $this->batchUrl();
        $former = $this->formerWorker;
        $needed = \App\Support\VdrBiodata::neededFor($workorder);
        $optional = fn (string $column): ?string => isset($needed[$column]) ? null : 'Optional';
        $title = $editing ? 'Edit Worker' : 'Add Worker';
    @endphp

    @unless ($fullPage)
        <x-breadcrumbs :items="[
            ['label' => 'VDR'],
            ['label' => 'All VDRs', 'href' => route('vdr.workorders.index')],
            ['label' => 'Workorder Details', 'href' => route('vdr.workorders.show', $workorder)],
            ['label' => 'Batch Details', 'href' => $backUrl],
            ['label' => $title],
        ]" />
    @endunless

    <div>
        <flux:heading size="xl" level="1">{{ $title }}</flux:heading>
        @include('livewire.vdr.partials.batch-line')
    </div>

    <x-callout-stack>
        @error('form')
            <div class="approval-callout">
                <flux:callout variant="danger" icon="circle-exclamation-point" :heading="$message" />
            </div>
        @enderror

        @if ($former)
            <div class="approval-callout">
                <flux:callout color="amber" icon="user-check" :heading="'This passport no. was in Labour before: '.$former->name"
                    :text="'They are no longer active ('.$former->substatusLabel().'). Check it is the same person before you go on.'" />
            </div>
        @endif

        @unless ($editing)
            <div class="approval-callout is-info">
                @include('livewire.vdr.partials.quota-places')
            </div>
        @endunless
    </x-callout-stack>

    <form wire:submit="submit" class="application-form">
        <flux:card size="sm">
            <flux:heading>Passport and personal details</flux:heading>
            <flux:text class="card-header-text">The batch is for workers from {{ $batch->country }}.</flux:text>
            <div class="form-grid card-form">
                <flux:field class="span-2">
                    <flux:label>{{ $labels['name'] }}</flux:label>
                    <flux:input wire:model="form.name" placeholder="As in the passport" />
                    <flux:error name="form.name" />
                </flux:field>
                <flux:select wire:model="form.gender" variant="listbox" :label="$labels['gender']" placeholder="Choose">
                    @foreach (\App\Support\VdrBiodata::GENDERS as $key => $label)
                        <flux:select.option :value="$key">{{ $label }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:date-picker wire:model="form.date_of_birth" :label="$labels['date_of_birth']" :max="today()->subYears(18)->toDateString()" />
                <flux:input wire:model="form.place_of_birth" :label="$labels['place_of_birth']" />
                <flux:input wire:model.live.blur="form.passport_no" :label="$labels['passport_no']" placeholder="e.g. C1234567" />
                <flux:input wire:model="form.passport_issue_place" :label="$labels['passport_issue_place']" :badge="$optional('passport_issue_place')" />
                <flux:date-picker wire:model="form.passport_expires_at" :label="$labels['passport_expires_at']" />
            </div>
        </flux:card>

        <flux:card size="sm">
            <flux:heading>Application</flux:heading>
            <div class="card-header-text">
                <flux:text inline>The biodata type says who prepared the biodata, CLAB or the contractor.</flux:text>
                @include('livewire.vdr.partials.biodata-types-info')
            </div>
            <div class="form-grid card-form">
                <flux:select wire:model.live="form.biodata_type" variant="listbox" :label="$labels['biodata_type']" placeholder="Choose the biodata type">
                    @foreach (\App\Support\VdrBiodata::typesFor($workorder) as $key => $label)
                        <flux:select.option :value="$key">{{ $label }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:select wire:model="form.trade" variant="listbox" searchable :label="$labels['trade']" placeholder="Choose a trade">
                    @foreach (\App\Support\OptionLists::codes('work-trades', $editing?->trade) as $code => $name)
                        <flux:select.option :value="(string) $code">{{ $name }} ({{ $code }})</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:field>
                    <flux:label :badge="\App\Support\VdrBiodata::needsRecruiter($form['biodata_type'] ?? null) ? null : 'Optional'">{{ $labels['recruiter_id'] }}</flux:label>
                    <flux:select wire:model="form.recruiter_id" variant="listbox" searchable placeholder="Choose a recruiter" clearable>
                        @foreach ($this->recruiterOptions as $recruiter)
                            <flux:select.option :value="(string) $recruiter->id" wire:key="recruiter-{{ $recruiter->id }}">{{ $recruiter->optionLabel() }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:error name="form.recruiter_id" />
                </flux:field>
                <flux:input wire:model="form.salary" type="number" step="0.01" min="0" :label="$labels['salary']" :badge="$optional('salary')" />
            </div>
        </flux:card>

        <flux:card size="sm">
            <flux:heading>Home and next of kin</flux:heading>
            <div class="form-grid card-form">
                <flux:field class="span-2">
                    <flux:label badge="Optional">{{ $labels['home_address'] }}</flux:label>
                    <flux:input wire:model="form.home_address" placeholder="In their own country" />
                    <flux:error name="form.home_address" />
                </flux:field>
                <flux:input wire:model="form.next_of_kin_name" :label="$labels['next_of_kin_name']" badge="Optional" />
                <flux:input wire:model="form.next_of_kin_relationship" :label="$labels['next_of_kin_relationship']" badge="Optional" placeholder="e.g. Wife" />
            </div>
        </flux:card>

        <div class="settings-actions">
            <flux:button variant="filled" :href="$backUrl" wire:navigate>Cancel</flux:button>
            @if ($editing)
                <flux:button type="submit" variant="primary">Save worker</flux:button>
            @else
                @php $full = (bool) $workorder->quotaProblem(); @endphp
                <flux:button wire:click="saveAndAddAnother" :disabled="$full">Save and add another</flux:button>
                <flux:button type="submit" variant="primary" :disabled="$full">Add worker</flux:button>
            @endif
        </div>
    </form>
</div>
