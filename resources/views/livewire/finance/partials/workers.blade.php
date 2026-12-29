{{-- How many workers a payment advice or receipt is for, and from which country: needed for some payment types; and for a renewal, which levy (KeysInFees) --}}
@php $about = \App\Models\Receipt::TYPES[$paymentType] ?? []; @endphp
<flux:field>
    <flux:label :badge="($about['workers'] ?? false) ? null : 'Optional'">Number of workers</flux:label>
    <flux:input wire:model.live.blur="workersCount" type="number" min="1" />
    <flux:error name="workersCount" />
</flux:field>

<flux:field>
    <flux:label :badge="($about['country'] ?? false) ? null : 'Optional'">Workers' country</flux:label>
    <flux:select wire:model.live="country" variant="listbox" searchable clearable placeholder="Choose the country">
        @foreach (\App\Support\OptionLists::values('nationalities', $this->editing?->country) as $option)
            <flux:select.option :value="$option">{{ $option }}</flux:select.option>
        @endforeach
    </flux:select>
    <flux:error name="country" />
</flux:field>

@if ($this->hasLevyChoice())
    <flux:radio.group wire:model.live="levy" variant="segmented" label="Levy">
        @foreach ($this::LEVIES as $key => $label)
            <flux:radio :value="$key" :label="$label" wire:key="levy-{{ $key }}" />
        @endforeach
    </flux:radio.group>
@endif
