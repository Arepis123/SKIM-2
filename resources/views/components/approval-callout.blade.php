{{--
    Where a request for approval stands, shown on the record it is about (leave, special pass, local transfer, VDR, renewal).
    <x-approval-callout :request="$leave->approvalRequest" :next="$leave->status() === 'approved'" />
    next: show the step staff take once it is approved. closable: a close button hides it for this visit.
    link: a button to the request in Notifications, for whoever may decide it now (not where it is already open).
    While it waits it names the step it waits at and its approver.
    It mostly says where the request stands: in a callout-stack it comes after those to act on (is-info), unless it
    waits for this user or was returned for correction.
--}}
@props(['request' => null, 'next' => true, 'closable' => false, 'link' => true])

@php
    $by = $request?->deciderLabel();
    // The step it waits at, and who approves it now
    $step = $request?->currentStep();
    $approver = $step?->approver();
    // It waits for this user (its approver, or their stand-in); a Super Admin may decide it too
    $mine = (bool) $step?->flowStep?->isDecidableBy(auth()->user());
    $decide = $link && $step && $request->canBeDecidedBy(auth()->user());
    $draft = (bool) $request?->subject?->isDraft();
    $again = $request?->subject_type === 'payment_request' && $request->subject ? " It can be sent again, or cancelled, in {$request->subject->whereItIs()}." : ' It is a draft until it is sent for approval again.';
    $sent = $request ? 'Sent on '.$request->requested_at->format('d M Y, g:i a').'.' : '';

    // [color, icon, heading, text, info: more in an Info tooltip]
    $callout = match ($request?->status) {
        'pending' => $step ? [$mine ? 'sky' : 'amber', $mine ? 'user-check' : 'clock', ($mine ? 'Your step: ' : 'Pending: ').$step->name.($approver && ! $approver->is(auth()->user()) ? ' ('.$approver->name.')' : ''), $sent,
            match (true) { $mine => null, ($standIn = $step->standIn()) !== null => $approver->name.' and '.$standIn->name.', who stands in for them, have been notified. The first decision in Approval Requests counts.',
                $approver !== null => $approver->name.' has been notified, and decides it in Approval Requests.', default => 'The step has no approver yet: a Super Admin can decide it, or pick one in Configuration > Approval Steps.' }] : null,
        'approved' => ['green', 'circle-check', 'Approved by '.$by.' on '.$request->decided_at->format('d M Y'),
            trim(($request->decision_note ? 'Note: '.$request->decision_note.' ' : '').($next ? $request->approvedNote() : '')) ?: null, null],
        'rejected' => ['red', 'circle-x', 'Rejected by '.$by.' on '.$request->decided_at->format('d M Y'), ($then = $request->subject?->onceRejected()) ? 'Reason: '.str((string) $request->decision_note)->finish('.').' '.$then : 'Reason: '.$request->decision_note, null],
        // Sent back to be put right
        'returned' => ['orange', 'undo-2', 'Returned for correction by '.$by.' on '.$request->decided_at->format('d M Y'),
            'Reason: '.str((string) $request->decision_note)->finish('.').($draft ? $again : ''), null],
        'taken_back' => ['zinc', 'undo-2', 'Taken back by '.$by.' on '.$request->decided_at->format('d M Y'), $draft ? trim($again) : null, null],
        default => null,
    };
@endphp

@if ($callout)
    @php [$color, $icon, $heading, $text, $info] = $callout; @endphp
    <div @class(['approval-callout', 'is-info' => ! $mine && ! ($draft && $request->status === 'returned')]) @if ($closable) x-data="{ open: true }" x-show="open" @endif>
        <flux:callout :color="$color" :icon="$icon" :heading="$heading">
            @if ($text)
                <flux:callout.text>
                    {{ $text }}
                    @if ($info)
                        <x-info about="the approval"><p>{{ $info }}</p></x-info>
                    @endif
                </flux:callout.text>
            @endif
            @if ($decide)
                <x-slot name="actions">
                    <flux:button size="sm" :href="route('notifications', ['request' => $request->id])" wire:navigate>Open the request</flux:button>
                </x-slot>
            @endif
            @if ($closable)
                <x-slot name="controls">
                    <flux:button size="sm" variant="ghost" icon="x" aria-label="Close" x-on:click="open = false" />
                </x-slot>
            @endif
        </flux:callout>
    </div>
@endif
