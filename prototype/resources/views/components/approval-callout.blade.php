{{--
    Where a request to Management stands, shown on the record it is about (leave, special pass).
    <x-approval-callout :request="$leave->approvalRequest" :next="$leave->status() === 'approved'" />
    next: show the step staff take once it is approved.
--}}
@props(['request' => null, 'next' => true])

@if ($request)
    @php $by = $request->decider?->name ?? 'Management'; @endphp
    <div class="approval-callout">
        @switch ($request->status)
            @case('pending')
                <flux:callout color="amber" icon="clock" heading="Waiting for Management approval"
                    :text="'Sent by '.$request->requester->name.' on '.$request->requested_at->format('d M Y, g:i a').'. Every Management user is notified; the first to decide closes it.'" />
                @break
            @case('approved')
                <flux:callout color="green" icon="circle-check" :heading="'Approved by '.$by.' on '.$request->decided_at->format('d M Y')"
                    :text="trim(($request->decision_note ? 'Note: '.$request->decision_note.' ' : '').($next ? 'Next: '.lcfirst($request->nextStep()) : '')) ?: null" />
                @break
            @case('rejected')
                <flux:callout color="red" icon="circle-x" :heading="'Rejected by '.$by.' on '.$request->decided_at->format('d M Y')" :text="'Reason: '.$request->decision_note" />
                @break
        @endswitch
    </div>
@endif
