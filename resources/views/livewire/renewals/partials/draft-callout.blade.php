{{-- In a renewal draft's callout stack: what is missing before it can be processed, or who can mark it as processed.
     stage: "Draft" or "FOMEMA started". missing: documents still to tick off. ready: said once nothing is missing;
     more: more about it, in Info. --}}
@php
    $missing ??= [];
    $more ??= null;
@endphp
<div @class(['approval-callout', 'is-info' => ! $processProblem && ! $canProcess]) x-data="{ open: true }" x-show="open">
    <flux:callout icon="pencil" color="sky" :heading="$stage.($canProcess ? ': check it, then mark it as processed' : ': to be marked as processed')">
        <flux:callout.text>
            @if ($missing)
                Tick off {{ count($missing) }} required {{ str('document')->plural(count($missing)) }} first.
                <x-info about="the documents still to tick off">
                    @foreach ($missing as $document)
                        <p>{{ $document }}</p>
                    @endforeach
                </x-info>
            @elseif ($processProblem)
                {{ $processProblem }}
            @elseif ($canProcess)
                {{ $ready }}
                @if ($more)
                    <x-info about="the draft"><p>{{ $more }}</p></x-info>
                @endif
            @elseif ($this->processors->isNotEmpty())
                {{ $this->processors->join(', ', ' or ') }} can mark it as processed.
                <x-info about="this step">
                    <p>It is then sent for approval.</p>
                    <p>{{ $ready }}{{ $more ? ' '.$more : '' }}</p>
                </x-info>
            @else
                No one on the Processed by Operation list can mark it as processed.
                <x-info about="this step">
                    <p>A Super Admin can do it, or add someone to the list in Super Admin > Configuration > Status Lists.</p>
                </x-info>
            @endif
        </flux:callout.text>
        <x-slot name="controls">
            <flux:button size="sm" variant="ghost" icon="x" aria-label="Close" x-on:click="open = false" />
        </x-slot>
    </flux:callout>
</div>
