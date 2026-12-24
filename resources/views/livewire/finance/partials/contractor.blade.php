{{-- The payer on a payment advice or receipt, if a contractor (KeysInFees) --}}
<flux:field>
    <flux:label badge="Optional">Contractor</flux:label>
    <flux:select wire:model.live="contractorId" variant="combobox" :filter="false" placeholder="Search name or CLAB ID">
        <x-slot name="input">
            <flux:select.input wire:model.live.debounce.300ms="contractorSearch" clearable />
        </x-slot>

        @foreach ($this->contractorOptions as $option)
            <flux:select.option :value="(string) $option->id" wire:key="contractor-{{ $option->id }}">{{ $option->isClab() ? 'CLAB' : $option->name.' · '.$option->clab_id }}</flux:select.option>
        @endforeach
    </flux:select>
    <flux:description>Leave it empty for anyone else, and type the name.</flux:description>
    <flux:error name="contractorId" />
</flux:field>
