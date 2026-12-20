{{--
    Where a request for the CEO's approval stands, shown on the record it is about (leave, special pass, local transfer, VDR, renewal).
    <x-approval-callout :request="$leave->approvalRequest" :next="$leave->status() === 'approved'" />
    next: show the step staff take once it is approved. closable: a close button hides it for this visit.
    It only says where the request stands: in a callout-stack it comes after those to act on (is-info).
--}}
@props(['request' => null, 'next' => true, 'closable' => false])

@php
    $by = $request?->decider?->name ?? 'the CEO';

    // [color, icon, heading, text, info: more in an Info tooltip]
    $callout = match ($request?->status) {
        'pending' => ['amber', 'clock', "Waiting for the CEO's approval",
            'Sent on '.$request->requested_at->format('d M Y, g:i a').'.', 'The CEO has been notified, and decides it in Notifications.'],
        'approved' => ['green', 'circle-check', 'Approved by '.$by.' on '.$request->decided_at->format('d M Y'),
            trim(($request->decision_note ? 'Note: '.$request->decision_note.' ' : '').($next ? $request->approvedNote() : '')) ?: null, null],
        'rejected' => ['red', 'circle-x', 'Rejected by '.$by.' on '.$request->decided_at->format('d M Y'), 'Reason: '.$request->decision_note, null],
        default => null,
    };
@endphp

@if ($callout)
    @php [$color, $icon, $heading, $text, $info] = $callout; @endphp
    <div class="approval-callout is-info" @if ($closable) x-data="{ open: true }" x-show="open" @endif>
        <flux:callout :color="$color" :icon="$icon" :heading="$heading">
            @if ($text)
                <flux:callout.text>
                    {{ $text }}
                    @if ($info)
                        <x-info about="the CEO's approval"><p>{{ $info }}</p></x-info>
                    @endif
                </flux:callout.text>
            @endif
            @if ($closable)
                <x-slot name="controls">
                    <flux:button size="sm" variant="ghost" icon="x" aria-label="Close" x-on:click="open = false" />
                </x-slot>
            @endif
        </flux:callout>
    </div>
@endif
