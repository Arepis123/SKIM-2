{{--
    Where a request to Management stands, shown on the record it is about (leave, special pass, local transfer).
    <x-approval-callout :request="$leave->approvalRequest" :next="$leave->status() === 'approved'" />
    next: show the step staff take once it is approved. closable: a close button hides it for this visit.
--}}
@props(['request' => null, 'next' => true, 'closable' => false])

@php
    $by = $request?->decider?->name ?? 'Management';

    // [color, icon, heading, text]
    $callout = match ($request?->status) {
        'pending' => ['amber', 'clock', 'Waiting for Management approval',
            'Sent by '.$request->requester->name.' on '.$request->requested_at->format('d M Y, g:i a').'. Every Management user is notified; the first to decide closes it.'],
        'approved' => ['green', 'circle-check', 'Approved by '.$by.' on '.$request->decided_at->format('d M Y'),
            trim(($request->decision_note ? 'Note: '.$request->decision_note.' ' : '').($next ? 'Next: '.lcfirst($request->nextStep()) : '')) ?: null],
        'rejected' => ['red', 'circle-x', 'Rejected by '.$by.' on '.$request->decided_at->format('d M Y'), 'Reason: '.$request->decision_note],
        default => null,
    };
@endphp

@if ($callout)
    @php [$color, $icon, $heading, $text] = $callout; @endphp
    <div class="approval-callout" @if ($closable) x-data="{ open: true }" x-show="open" @endif>
        <flux:callout :color="$color" :icon="$icon" :heading="$heading" :text="$text">
            @if ($closable)
                <x-slot name="controls">
                    <flux:button size="sm" variant="ghost" icon="x" aria-label="Close" x-on:click="open = false" />
                </x-slot>
            @endif
        </flux:callout>
    </div>
@endif
