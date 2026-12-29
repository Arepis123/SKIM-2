{{--
    On the page of an application rejected in approval (Models\Concerns\ClosesOffRejection): while it waits to be closed
    off, who chooses what to undo; once it is, that it was rejected, with what else to say in the slot.
    <x-rejection-callout :record="$batch" what="batch">Its quota places were given back.</x-rejection-callout>
--}}
@props(['record', 'what'])

@php
    $request = $record->approvalRequest;
    $waits = $record->isToCloseOff();
    $mine = $record->canCloseOff(auth()->user());
    $closers = $waits && ! $mine ? $record->closers()->pluck('name') : collect();
@endphp

<div @class(['approval-callout', 'is-info' => ! $mine])>
    <flux:callout color="red" icon="circle-x" :heading="'Rejected in approval by '.$request?->deciderLabel().' on '.$request?->decided_at?->format('d M Y')">
        <flux:callout.text>
            Reason: {{ str((string) $request?->decision_note)->finish('.') }}
            @if ($waits)
                {{ match (true) {
                    $mine => 'Choose what to undo, to close it off.',
                    $closers->count() === 1 => $closers->first().' chooses what to undo, then it is closed off.',
                    default => 'Anyone who can change it chooses what to undo, then it is closed off.',
                } }}
                <x-info about="closing it off">
                    <p>It can't be sent again. If it is still needed, open a new one once this one is closed off.</p>
                    <p>Until then its workers can't be in another {{ $what }}, and a reminder goes out each morning.</p>
                </x-info>
            @else
                {{ $slot }}
            @endif
        </flux:callout.text>
    </flux:callout>
</div>
