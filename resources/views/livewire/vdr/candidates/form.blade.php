{{-- VDR > Candidates > Add candidate, or changing one until their batch is received --}}
<div class="list-page">
    @php
        $editing = $this->editing;
        $backUrl = route('vdr.candidates.index');
        // In a draft batch: its country, and its contractor's
        $batch = $editing?->batchWorker?->batch;
        $former = $this->formerWorker;
    @endphp

    <x-breadcrumbs :items="[
        ['label' => 'VDR'],
        ['label' => 'Candidates', 'href' => $backUrl],
        ['label' => $editing ? 'Edit Candidate' : 'Add Candidate'],
    ]" />

    <div>
        <flux:heading size="xl" level="1">{{ $editing ? 'Edit Candidate' : 'Add Candidate' }}</flux:heading>
        <flux:subheading>
            @if ($batch)
                {{ $editing->name }} is in draft batch <flux:link :href="route('vdr.batches.show', $batch)" wire:navigate>{{ $batch->batch_no }}</flux:link>. What you change here changes there too.
            @elseif ($editing)
                {{ $editing->name }}, not in a batch yet.
            @else
                A worker to apply for. Once added, they can be picked for a VDR batch.
            @endif
        </flux:subheading>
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
    </x-callout-stack>

    <form wire:submit="submit" class="application-form">
        <flux:card size="sm">
            <flux:heading>Passport and personal details</flux:heading>
            <div class="form-grid card-form">
                <flux:field class="span-2">
                    <flux:label>{{ $labels['name'] }}</flux:label>
                    <flux:input wire:model="form.name" placeholder="As in the passport" />
                    <flux:error name="form.name" />
                </flux:field>
                <flux:input wire:model.live.blur="form.passport_no" :label="$labels['passport_no']" placeholder="e.g. C1234567" />
                <flux:date-picker wire:model="form.passport_expires_at" :label="$labels['passport_expires_at']" />
                <flux:input wire:model="form.passport_issue_place" :label="$labels['passport_issue_place']" badge="Optional" />
                <flux:select wire:model="form.gender" variant="listbox" :label="$labels['gender']" placeholder="Choose">
                    @foreach (\App\Models\VdrBiodata::GENDERS as $key => $label)
                        <flux:select.option :value="$key">{{ $label }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:date-picker wire:model="form.date_of_birth" :label="$labels['date_of_birth']" :max="today()->subYears(18)->toDateString()" />
                <flux:input wire:model="form.place_of_birth" :label="$labels['place_of_birth']" badge="Optional" />
                <flux:select wire:model="form.nationality" variant="listbox" :label="$labels['nationality']" placeholder="Choose a country" :disabled="(bool) $batch">
                    @foreach (\App\Models\VdrBiodata::COUNTRIES as $option)
                        <flux:select.option :value="$option">{{ $option }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>
        </flux:card>

        <flux:card size="sm">
            <flux:heading>Application</flux:heading>
            <div class="card-header-text">
                <flux:text inline>OWN is the contractor's own candidate, CLAB is CLAB's.</flux:text>
                <x-info about="the biodata">
                    <p>Only their contractor can apply for an OWN candidate. Any contractor can apply for a CLAB one.</p>
                    @if ($batch)
                        <p>The country, biodata and contractor stay while they are in a batch. Take them out of it to change these.</p>
                    @endif
                </x-info>
            </div>

            <div class="form-grid card-form">
                <flux:select wire:model.live="form.type" variant="listbox" :label="$labels['type']" placeholder="OWN or CLAB" :disabled="(bool) $batch">
                    @foreach (\App\Models\VdrBiodata::TYPES as $key => $label)
                        <flux:select.option :value="$key">{{ $label }}</flux:select.option>
                    @endforeach
                </flux:select>

                @if (($form['type'] ?? '') === 'own')
                    <flux:field class="span-2">
                        <flux:label>{{ $labels['contractor_id'] }}</flux:label>
                        <flux:select wire:model="form.contractor_id" variant="combobox" :filter="false" placeholder="Search name or CLAB ID" :disabled="(bool) $batch">
                            <x-slot name="input">
                                <flux:select.input wire:model.live.debounce.300ms="contractorSearch" />
                            </x-slot>

                            @foreach ($this->contractorOptions as $option)
                                <flux:select.option :value="(string) $option->id" wire:key="candidate-contractor-{{ $option->id }}">{{ $option->name }} · {{ $option->clab_id }}</flux:select.option>
                            @endforeach
                        </flux:select>
                        <flux:error name="form.contractor_id" />
                    </flux:field>
                @endif

                <flux:select wire:model="form.trade" variant="listbox" searchable :label="$labels['trade']" placeholder="Choose a trade">
                    @foreach (\App\Support\OptionLists::codes('work-trades', $editing?->trade) as $code => $name)
                        <flux:select.option :value="(string) $code">{{ $name }} ({{ $code }})</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:field>
                    <flux:label badge="Optional">{{ $labels['recruiter_id'] }}</flux:label>
                    <flux:select wire:model="form.recruiter_id" variant="listbox" searchable placeholder="Choose a recruiter" clearable>
                        @foreach ($this->recruiterOptions as $recruiter)
                            <flux:select.option :value="(string) $recruiter->id" wire:key="recruiter-{{ $recruiter->id }}">{{ $recruiter->optionLabel() }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:error name="form.recruiter_id" />
                </flux:field>
                <flux:input wire:model="form.salary" type="number" step="0.01" min="0" :label="$labels['salary']" badge="Optional" />
                <flux:date-picker wire:model="form.received_at" :label="$labels['received_at']" :max="today()->toDateString()" />
                <flux:input wire:model="form.reference_no" :label="$labels['reference_no']" :badge="$editing ? null : 'Optional'" :placeholder="$editing ? null : 'SKIM gives one if left blank'" />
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
            <flux:button type="submit" variant="primary">{{ $editing ? 'Save candidate' : 'Add candidate' }}</flux:button>
        </div>
    </form>
</div>
