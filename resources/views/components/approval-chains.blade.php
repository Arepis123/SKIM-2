{{--
    The approval of an application shown in a flyout, where there is no room for x-approval-rounds' table: each round it
    was sent in, the latest first, as its chain (x-approval-chain), and how a round ended when there was more than one.
    <x-approval-chains :requests="$leave->approvalRequests" />
    requests: oldest first, with their requester and steps' approvers (ApprovalRequest::WITH_APPROVERS).
--}}
@props(['requests'])

@if ($requests->isNotEmpty())
    <div class="approval-chains">
        <flux:heading>Approval</flux:heading>

        @foreach ($requests->reverse()->values() as $request)
            <div wire:key="approval-chain-{{ $request->id }}">
                @if ($requests->count() > 1)
                    <flux:text size="sm">Round {{ $requests->count() - $loop->index }}{{ ($ended = $request->endedLine()) ? '. '.$ended : '' }}</flux:text>
                @endif
                <x-approval-chain :request="$request" />
            </div>
        @endforeach
    </div>
@endif
