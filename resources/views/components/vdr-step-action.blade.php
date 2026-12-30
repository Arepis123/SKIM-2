{{-- The button for a VDR batch's next step ($step, one of VdrBatch::pendingSteps(), at $stage): to a page of its own, to a new
     payment request for the batch, with a second one for what is recorded when none is needed ('other'), or opening its
     form on the batch page. $fromHere: what goes with a link so the page comes back here --}}
@props(['stage', 'step', 'batch', 'fromHere' => []])

@if (isset($step['page']))
    <flux:button :attributes="$attributes" :href="route('vdr.batches.record', ['batch' => $batch, 'stage' => $step['page'], ...$fromHere])" wire:navigate>{{ $step['action'] }}</flux:button>
@elseif (isset($step['pay']))
    @if (isset($step['other']))
        <flux:button :attributes="$attributes->except('variant')" wire:click="startProgress('{{ $stage }}')">{{ $step['other'] }}</flux:button>
    @endif
    <flux:button :attributes="$attributes" :href="$batch->paymentPage($step['pay'])" wire:navigate>{{ $step['action'] }}</flux:button>
@else
    <flux:button :attributes="$attributes" wire:click="startProgress('{{ $stage }}')">{{ $step['action'] }}</flux:button>
@endif
