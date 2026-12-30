{{-- Finance > New payment advice, or correcting one: what it is for, whom it is to, then the fees to pay --}}
<div class="list-page">
    @php
        $editing = $this->editing;
        $listUrl = route('finance.advices.index');
        $backUrl = $editing ? route('finance.advices.show', $editing) : $listUrl;
    @endphp

    <x-breadcrumbs :items="[
        ['label' => 'Finance'],
        ['label' => 'Payment Advices', 'href' => $listUrl],
        ...($editing ? [['label' => $editing->advice_no, 'href' => $backUrl], ['label' => 'Edit']] : [['label' => 'New Payment Advice']]),
    ]" />

    <div>
        <flux:heading size="xl" level="1">{{ $editing ? 'Edit Payment Advice '.$editing->advice_no : 'New Payment Advice' }}</flux:heading>
        <flux:subheading>
            {{ $editing
                ? 'It keeps its number and payment type. What you change is in the Activity Logs.'
                : 'What a contractor is to pay. Choose the payment type and the workers: SKIM works out the usual fees, and you can change any of them.' }}
        </flux:subheading>
    </div>

    <form wire:submit="submit" class="application-form">
        <flux:card size="sm">
            <flux:heading>Payment advice</flux:heading>
            <div class="form-grid card-form">
                <flux:select wire:model.live="paymentType" variant="listbox" searchable label="Payment type" placeholder="What it is for" :disabled="$editing !== null">
                    @foreach ($this->paymentTypes() as $key => $meta)
                        <flux:select.option :value="$key">{{ $meta['label'] }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:date-picker wire:model="issuedOn" label="Date" :max="today()->toDateString()" />

                @include('livewire.finance.partials.workers')
            </div>
        </flux:card>

        <flux:card size="sm">
            <flux:heading>Issued to</flux:heading>
            <div class="form-grid card-form">
                @include('livewire.finance.partials.contractor')

                <flux:field class="span-2">
                    <flux:label badge="Optional">Name</flux:label>
                    <flux:input wire:model="issuedTo" placeholder="If it is empty, the contractor's name is printed" />
                    <flux:error name="issuedTo" />
                </flux:field>

                <flux:field class="span-2">
                    <flux:label badge="Optional">Address</flux:label>
                    <flux:textarea wire:model="address" rows="4" />
                    <flux:error name="address" />
                </flux:field>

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
            </div>
        </flux:card>

        @include('livewire.finance.partials.fees')

        <flux:card size="sm">
            <flux:field>
                <flux:label badge="Optional">Remarks</flux:label>
                <flux:textarea wire:model="remarks" rows="2" :placeholder="'Printed on the payment advice, '.($this->hasOtherFees() ? 'so say what it is for' : 'e.g. PLKS renewal for 3 workers')" />
                <flux:error name="remarks" />
            </flux:field>
        </flux:card>

        <div class="settings-actions">
            <flux:button variant="filled" :href="$backUrl" wire:navigate>Cancel</flux:button>
            <flux:button type="submit" variant="primary">{{ $editing ? 'Save payment advice' : 'Issue payment advice' }}</flux:button>
        </div>
    </form>
</div>
