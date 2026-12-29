{{-- The contractor on a payment advice, if it is to one, or on a receipt ($required: when a contractor pays) (KeysInFees) --}}
<flux:field wire:key="contractor-field" @class(['span-2' => $required ?? false])>
    <flux:label :badge="($required ?? false) ? null : 'Optional'">Contractor</flux:label>
    <flux:select wire:model.live="contractorId" variant="combobox" :filter="false" placeholder="Search name or CLAB ID">
        <x-slot name="input">
            <flux:select.input wire:model.live.debounce.300ms="contractorSearch" clearable />
        </x-slot>

        @foreach ($this->contractorOptions as $option)
            <flux:select.option :value="(string) $option->id" wire:key="contractor-{{ $option->id }}">{{ $option->isClab() ? 'CLAB' : $option->name.' · '.$option->clab_id }}</flux:select.option>
        @endforeach
    </flux:select>
    @unless ($required ?? false)
        <flux:description>Not for a contractor? Leave it empty and key in the name.</flux:description>
    @endunless
    <flux:error name="contractorId" />
</flux:field>
