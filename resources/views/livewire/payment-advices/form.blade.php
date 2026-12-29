{{-- Renewal and VDR > Payment Advices > New, or correcting one: who is to pay and every fee are SKIM's; staff choose the workers
     when there is no application yet, and key in only whom it is for the attention of, their phone and the remarks --}}
<div class="list-page">
    @php
        $vdr = $module === 'vdr';
        $editing = $this->editing;
        $subject = $this->subject;
        $contractor = $this->contractor;
        $contractorProblem = $this->contractorProblem();
        $work = $this->work;
        $workProblem = $editing ? null : $work?->problem();
        $preview = $this->preview;
        $options = $editing ? [] : ($work?->options() ?? []);
        $rm = fn ($amount) => number_format((float) $amount, 2);
        $what = $vdr ? 'batch' : 'renewal';
        // Not from the contractor itself while editing: as printed on the advice
        $to = $editing ? [$editing->issued_to, implode(', ', preg_split('/\s*\R\s*/', (string) $editing->address))] : [$contractor?->name, implode(', ', $contractor?->hqAddressLines() ?? [])];
    @endphp

    <x-breadcrumbs :items="[
        ['label' => $vdr ? 'VDR' : 'Renewal'],
        ['label' => 'Payment Advices', 'href' => route($vdr ? 'vdr.advices.index' : 'renewals.advices.index')],
        ['label' => $editing ? 'Edit '.$editing->advice_no : 'New Payment Advice'],
    ]" />

    <div>
        <flux:heading size="xl" level="1">{{ $editing ? 'Edit Payment Advice '.$editing->advice_no : 'New Payment Advice' }}</flux:heading>
        <flux:subheading>
            {{ match (true) {
                $editing !== null => 'The attention, phone and remarks can be changed. For anything else, withdraw it and issue a new one.',
                $subject !== null => 'What the contractor is to pay for '.($vdr ? 'VDR batch '.$subject->batch_no : 'PLKS renewal '.$subject->workorder_no).'. SKIM works out the fees.',
                $vdr => 'For a contractor with no VDR batch yet. SKIM works out the fees from the payment type, the number of workers and their country.',
                default => 'For a contractor with no renewal yet. Pick the workers to renew: SKIM works out the fees.',
            } }}
        </flux:subheading>
    </div>

    <form wire:submit="submit" class="application-form">
        {{-- No application yet: whom and what it is for --}}
        @if (! $editing && ! $subject)
            <flux:card size="sm">
                <flux:heading>{{ $vdr ? 'Who is to pay, and for how many workers' : 'Who is to pay' }}</flux:heading>
                <div class="form-grid card-form">
                    <flux:field class="span-2">
                        <flux:label>Contractor</flux:label>
                        <flux:select wire:model.live="contractorId" variant="combobox" :filter="false" placeholder="Search the contractor by name or CLAB ID">
                            <x-slot name="input">
                                <flux:select.input wire:model.live.debounce.300ms="contractorSearch" clearable />
                            </x-slot>

                            @foreach ($this->contractorOptions as $option)
                                <flux:select.option :value="(string) $option->id" wire:key="contractor-{{ $option->id }}">{{ $option->name }} · {{ $option->clab_id }}</flux:select.option>
                            @endforeach
                        </flux:select>
                        <flux:error name="contractorId" />
                    </flux:field>

                    @if ($vdr)
                        <flux:select wire:model.live="vdrType" variant="listbox" label="Payment type" placeholder="Outsource or Case-to-Case" class="span-2">
                            @foreach (\App\Support\AdvisedWork::PAYMENT_TYPES['vdr'] as $key)
                                <flux:select.option :value="$key">{{ \App\Models\Receipt::TYPES[$key]['label'] }}</flux:select.option>
                            @endforeach
                        </flux:select>

                        <flux:field>
                            <flux:label>Number of workers</flux:label>
                            <flux:input wire:model.live.blur="workersCount" type="number" min="1" />
                            <flux:error name="workersCount" />
                        </flux:field>

                        <flux:select wire:model.live="country" variant="listbox" label="Workers' country" placeholder="Choose the country">
                            @foreach (\App\Support\VdrBiodata::COUNTRIES as $option)
                                <flux:select.option :value="$option">{{ $option }}</flux:select.option>
                            @endforeach
                        </flux:select>
                    @endif
                </div>
            </flux:card>

            @if ($contractorProblem)
                <flux:callout variant="danger" icon="circle-exclamation-point" heading="Membership expired" :text="$contractorProblem" />
            @endif

            @if (! $vdr && $contractor && ! $contractorProblem)
                @include('livewire.payment-advices.partials.pick-workers')
            @endif
        @endif

        {{-- Another one still waiting: it may be for the same workers --}}
        @if ($contractor && ($others = $this->otherAdvices)->isNotEmpty())
            <flux:callout color="amber" icon="triangle-exclamation-point"
                :heading="$contractor->name.' has '.($others->count() === 1 ? 'a payment advice' : 'payment advices').' awaiting payment already'"
                :text="$others->map(fn ($other) => $other->advice_no.' for '.($other->workersLabel() ?? 'no number of workers').($other->subject ? ' ('.$other->subjectLabel().')' : ''))->join('; ').'. Check that this one isn\'t for the same workers.'" />
        @endif

        @if ($workProblem)
            <flux:callout color="amber" icon="triangle-exclamation-point" heading="SKIM can't work out the fees" :text="$workProblem" />
        @endif

        @if ($contractor || $editing)
            <flux:card size="sm">
                <flux:heading>Issued to</flux:heading>
                <flux:text class="card-header-text">The name and address come from the contractor's record. If one is wrong, correct it there.</flux:text>
                <div>
                    <div>
                        <flux:text>Name</flux:text>
                        <flux:heading>{{ $to[0] }}</flux:heading>
                    </div>
                    <div>
                        <flux:text>Address</flux:text>
                        <flux:heading>{{ $to[1] ?: '—' }}</flux:heading>
                    </div>
                    <div>
                        <flux:text>For</flux:text>
                        <flux:heading>{{ $preview?->typeLabel() ?? ($vdr ? 'VDR' : 'Renewal Permit') }}{{ $preview ? ' · '.$preview->workersLabel() : '' }}</flux:heading>
                    </div>
                    <div>
                        <flux:text>Date</flux:text>
                        <flux:heading>{{ ($editing?->issued_on ?? today())->format('d M Y') }}</flux:heading>
                    </div>
                </div>
                <div class="form-grid card-form">
                    <flux:field>
                        <flux:label badge="Optional">Attention</flux:label>
                        <flux:input wire:model="attention" placeholder="The person in charge" />
                        <flux:error name="attention" />
                    </flux:field>

                    <flux:field>
                        <flux:label badge="Optional">Phone</flux:label>
                        <flux:phone wire:model="phone" country="MY" :country-order="['MY']" :countries="\App\Support\PhoneNumber::countries()" />
                        <flux:error name="phone" />
                    </flux:field>

                    <flux:field class="span-2">
                        <flux:label badge="Optional">Remarks</flux:label>
                        <flux:textarea wire:model="remarks" rows="2" placeholder="Printed on the payment advice" />
                        <flux:error name="remarks" />
                    </flux:field>
                </div>
            </flux:card>
        @endif

        {{-- What the records don't say, which changes the fees --}}
        @if ($options !== [] && $preview)
            <flux:card size="sm">
                <flux:heading>About these workers</flux:heading>
                <flux:text class="card-header-text">Tick what applies: the fees follow.</flux:text>
                <div class="card-form">
                    <flux:checkbox.group wire:model.live="options">
                        @foreach ($options as $key => $option)
                            <flux:checkbox :value="$key" :label="$option['label']" :description="$option['text']" wire:key="option-{{ $key }}" />
                        @endforeach
                    </flux:checkbox.group>
                </div>
            </flux:card>
        @endif

        @if ($preview)
            @include('livewire.finance.partials.fees-table', ['of' => $preview])
            @unless ($editing)
                <flux:text size="sm">
                    {{ $work->fromYear11 ? 'At the rates for year 11 and above. ' : '' }}Only Finance can change an amount, or add or take away any other fee.
                </flux:text>
            @endunless
        @endif

        <div class="settings-actions">
            <flux:button variant="filled" :href="$this->backUrl()" wire:navigate>Cancel</flux:button>
            <flux:button type="submit" variant="primary" :disabled="! $editing && ($contractorProblem || $workProblem)">{{ $editing ? 'Save payment advice' : 'Issue payment advice' }}</flux:button>
        </div>
    </form>
</div>
