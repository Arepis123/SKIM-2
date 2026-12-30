{{-- Where a payment request ($request) stands: its step in approval, when and how it was paid (for green cards, transferred), or why it ended --}}
<flux:badge size="sm" :color="$request->stageColor()">{{ $request->stageLabel() }}</flux:badge>
@if ($request->status === 'paid')
    <flux:text size="sm">{{ $request->isAdvance() ? 'Transferred ' : '' }}{{ $request->paid_at->format('d M Y') }}{{ $request->payment_ref ? ' · '.$request->payment_ref : '' }}</flux:text>
@elseif ($request->status === 'cancelled')
    <flux:text size="sm">{{ $request->cancel_reason }}</flux:text>
@elseif ($request->approvalRequest && ($request->status === 'rejected' || ($request->isDraft() && $request->approvalRequest->status === 'returned')))
    <flux:text size="sm">{{ $request->approvalRequest->deciderLabel() }}: {{ $request->approvalRequest->decision_note }}</flux:text>
@endif
