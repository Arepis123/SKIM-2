{{--
    The Approval tab of an application on its approval setup (GoesForApproval): each round it was sent in, the latest
    first, with its steps in order: who approves each, who decided it and for whom, and where it stands. Read only: a
    step is decided in Notifications.
    <x-approval-rounds :requests="$transfer->approvalRequests" what="transfer" />
    requests: oldest first, with steps and their approvers (ApprovalRequest::WITH_APPROVERS).
--}}
@props(['requests', 'what' => 'application'])

@forelse ($requests->reverse()->values() as $request)
    @php
        $many = $requests->count() > 1;
        $sent = 'Sent by '.$request->requesterName().' on '.$request->requested_at->format('d M Y, g:i a').'.';
    @endphp
    <flux:card size="sm" class="table-card" wire:key="approval-round-{{ $request->id }}">
        <div class="card-header">
            <div>
                <flux:heading>{{ $many ? 'Approval, round '.($requests->count() - $loop->index) : 'Approval' }}</flux:heading>
                <flux:text class="card-header-text">
                    {{ $sent }}
                    @if ($request->status === 'taken_back')
                        Taken back by {{ $request->decided_by_name ?? '—' }} on {{ $request->decided_at->format('d M Y, g:i a') }}.
                    @elseif ($loop->first)
                        The steps are done in this order, each in its approver's notifications.
                    @endif
                </flux:text>
            </div>
            @if ($many)
                <flux:badge size="sm" :color="$request->statusColor()">{{ $request->statusLabel() }}</flux:badge>
            @endif
        </div>

        <flux:table bleed container:class="directors-table" class="table-compact">
            <flux:table.columns>
                <flux:table.column>Step</flux:table.column>
                <flux:table.column>Status</flux:table.column>
                <flux:table.column>Approver</flux:table.column>
                <flux:table.column>Decided by</flux:table.column>
                <flux:table.column>Date</flux:table.column>
                <flux:table.column>Note</flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @foreach ($request->steps as $step)
                    @php
                        [$status, $color] = $request->standingOf($step);
                        $open = in_array($request->status, \App\Models\ApprovalRequest::OPEN, true);
                        $approver = match (true) {
                            $step->isDecided() => $step->on_behalf_of_name ?? $step->decided_by_name,
                            $open => $step->approver()?->name ?? 'No approver yet',
                            default => null,
                        };
                        $standIn = $open && $step->isWaiting() ? $step->standIn() : null;
                        $as = $step->isDecided() && $step->capacity !== 'approver' ? \App\Models\ApprovalRequestStep::CAPACITIES[$step->capacity] ?? null : null;
                    @endphp
                    <flux:table.row :key="'step-'.$step->id">
                        <flux:table.cell variant="strong">{{ $loop->iteration }}. {{ $step->name }}</flux:table.cell>
                        <flux:table.cell>
                            <flux:badge size="sm" :$color inset="top bottom">{{ $status }}</flux:badge>
                        </flux:table.cell>
                        <flux:table.cell>
                            {{ $approver ?? '—' }}
                            @if ($standIn)
                                <flux:text size="sm">or {{ $standIn->name }}, standing in</flux:text>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>{{ $step->decided_by_name ?? '—' }}{{ $as ? " ({$as})" : '' }}</flux:table.cell>
                        <flux:table.cell class="tabular">{{ $step->decided_at?->format('d M Y, g:i a') ?? '—' }}</flux:table.cell>
                        <flux:table.cell class="cell-wrap">{{ $step->note ?? '—' }}</flux:table.cell>
                    </flux:table.row>
                @endforeach
            </flux:table.rows>
        </flux:table>
    </flux:card>
@empty
    <flux:card size="sm">
        <flux:heading>Approval</flux:heading>
        <flux:text class="card-header-text">No approval is on record for this {{ $what }}.</flux:text>
    </flux:card>
@endforelse
