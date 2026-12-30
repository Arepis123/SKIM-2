{{-- The button for a renewal's next step ($step, one of pendingSteps()): to a page of its own, to a new payment request for
     the renewal, with a second one for what is recorded when none is needed ('other'), or opening its form on the renewal page --}}
@props(['step', 'renewal'])

@if (isset($step['page']))
    <flux:button :attributes="$attributes" :href="route($step['page'], $renewal)" wire:navigate>{{ $step['action'] }}</flux:button>
@elseif (isset($step['pay']))
    @if (isset($step['other']))
        <flux:button :attributes="$attributes->except('variant')" wire:click="startProgress('{{ $step['stage'] }}')">{{ $step['other'] }}</flux:button>
    @endif
    <flux:button :attributes="$attributes" :href="$renewal->paymentPage($step['pay'])" wire:navigate>{{ $step['action'] }}</flux:button>
@else
    <flux:button :attributes="$attributes" wire:click="startProgress('{{ $step['stage'] }}')">{{ $step['action'] }}</flux:button>
@endif
