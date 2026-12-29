{{-- The button for a renewal's next step ($step, one of pendingSteps()): to a page of its own, to a new payment request for
     the renewal, or opening its form on the renewal page --}}
@props(['step', 'renewal'])

@if (isset($step['page']))
    <flux:button :attributes="$attributes" :href="route($step['page'], $renewal)" wire:navigate>{{ $step['action'] }}</flux:button>
@elseif (isset($step['pay']))
    <flux:button :attributes="$attributes" :href="$renewal->paymentPage($step['pay'])" wire:navigate>{{ $step['action'] }}</flux:button>
@else
    <flux:button :attributes="$attributes" wire:click="startProgress('{{ $step['stage'] }}')">{{ $step['action'] }}</flux:button>
@endif
