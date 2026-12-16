{{-- Status tab: the contractor's status in SKIM and standing with CLAB (not membership) --}}
@php
    $history = $contractor->statusChanges;
    $expiredPermits = $contractor->workersWithExpiredPermits;
@endphp

@if ($expiredPermits->isNotEmpty())
    <flux:callout variant="danger" icon="triangle-exclamation-point">
        <flux:callout.heading>
            {{ $expiredPermits->count() }} worker {{ Str::plural('permit', $expiredPermits->count()) }} expired without an update to CLAB
        </flux:callout.heading>
        <flux:callout.text>
            @if ($contractor->status === 'suspended')
                The contractor stays suspended until every permit below is updated with CLAB.
            @else
                Under CLAB rules an active contractor with an expired permit is suspended automatically.
            @endif
        </flux:callout.text>
    </flux:callout>

    <flux:card size="sm" class="table-card">
        <div>
            <flux:heading>Expired worker permits</flux:heading>
            <flux:text class="card-header-text">Permit payment is due for these workers.</flux:text>
        </div>

        <flux:table bleed container:class="directors-table" class="table-compact">
            <flux:table.columns>
                <flux:table.column>Worker</flux:table.column>
                <flux:table.column>Passport no.</flux:table.column>
                <flux:table.column>Nationality</flux:table.column>
                <flux:table.column>Permit expired</flux:table.column>
                <flux:table.column align="end">Days overdue</flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @foreach ($expiredPermits as $worker)
                    <flux:table.row :key="'permit-'.$worker->id" class="hover-row">
                        <flux:table.cell variant="strong">{{ $worker->name }}</flux:table.cell>
                        <flux:table.cell>{{ $worker->passport_no }}</flux:table.cell>
                        <flux:table.cell>{{ $worker->nationality }}</flux:table.cell>
                        <flux:table.cell><span class="expiry-expired">{{ $worker->permit_expires_at->format('d M Y') }}</span></flux:table.cell>
                        <flux:table.cell align="end" class="tabular">{{ (int) $worker->permit_expires_at->diffInDays(today()) }}</flux:table.cell>
                    </flux:table.row>
                @endforeach
            </flux:table.rows>
        </flux:table>
    </flux:card>
@endif

<flux:card size="sm" class="table-card">
    <div class="card-header">
        <div>
            <flux:heading>Status history</flux:heading>
            <flux:text class="card-header-text">Every change to the contractor's status, with the reason and who made it.</flux:text>
        </div>

        @can('edit-module', 'contractor')
            <flux:button size="sm" variant="primary" icon="refresh-cw" :href="route('contractors.change-status', ['contractor' => $contractor->id])" wire:navigate>Change status</flux:button>
        @endcan
    </div>

    <flux:table bleed container:class="directors-table" class="table-compact">
        <flux:table.columns>
            <flux:table.column>Date</flux:table.column>
            <flux:table.column>From</flux:table.column>
            <flux:table.column>To</flux:table.column>
            <flux:table.column>Reason</flux:table.column>
            <flux:table.column>Changed by</flux:table.column>
        </flux:table.columns>

        <flux:table.rows>
            @forelse ($history as $change)
                <flux:table.row :key="'status-'.$change->id" class="hover-row">
                    <flux:table.cell class="tabular">{{ $change->changed_at->format('d M Y, h:i A') }}</flux:table.cell>
                    <flux:table.cell>
                        @if ($change->from_status)
                            <flux:badge size="sm" :color="$change->color($change->from_status)" inset="top bottom">{{ $change->label($change->from_status) }}</flux:badge>
                        @else
                            —
                        @endif
                    </flux:table.cell>
                    <flux:table.cell>
                        <flux:badge size="sm" :color="$change->color($change->to_status)" inset="top bottom">{{ $change->label($change->to_status) }}</flux:badge>
                    </flux:table.cell>
                    <flux:table.cell class="cell-wrap">{{ $change->reason }}</flux:table.cell>
                    <flux:table.cell>{{ $change->changed_by }}</flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="5">
                        <div class="table-empty">
                            <flux:heading>No status changes recorded</flux:heading>
                        </div>
                    </flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>
</flux:card>
