{{-- The contractor a payment advice is to, or whose receipt it is, with a $note under it if any (KeysInFees) --}}
<flux:field wire:key="contractor-field" class="span-2">
    <flux:label>Contractor</flux:label>
    <flux:select wire:model.live="contractorId" variant="combobox" :filter="false" placeholder="Search name or CLAB ID">
        <x-slot name="input">
            <flux:select.input wire:model.live.debounce.300ms="contractorSearch" clearable />
        </x-slot>

        @foreach ($this->contractorOptions as $option)
            <flux:select.option :value="(string) $option->id" wire:key="contractor-{{ $option->id }}">{{ $option->isClab() ? 'CLAB' : $option->name.' · '.$option->clab_id }}</flux:select.option>
        @endforeach
    </flux:select>
    @if ($note ?? null)
        <flux:description>{{ $note }}</flux:description>
    @endif
    <flux:error name="contractorId" />
</flux:field>
