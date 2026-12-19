{{-- A fee the official receipt can cover (PermitRenewal::FEES), as a tick box in a flux:checkbox.group,
     with what the fee is for in a tooltip on the "Info" beside it. --}}
@props(['value', 'fee'])

<div {{ $attributes->class('fee-tick') }}>
    <flux:checkbox :value="$value" :label="$fee['label']" />
    <x-info :about="$fee['label']">{{ $fee['description'] }}</x-info>
</div>
