{{-- Membership tab --}}
@php
    $renewals = $contractor->membershipRenewals;
    $statusColors = ['upcoming' => 'blue', 'current' => 'green', 'lapsed' => 'red', 'completed' => 'zinc'];
    $canEmail = $contractor->membership_status !== 'pending' && $contractor->membership_expires_at;
    $lastEmail = $contractor->membershipReminders->first();
@endphp

<flux:card size="sm" class="table-card">
    <div class="card-header">
        <div>
            <flux:heading>Membership history</flux:heading>
            <flux:text class="card-header-text">
                Every membership term paid for, newest first. Renewals are made outside SKIM.
                @if ($lastEmail)
                    Renewal email last sent {{ $lastEmail->sent_at->format('d M Y') }} by {{ $lastEmail->sent_by }}.
                @endif
            </flux:text>
        </div>

        @if ($canEmail && auth()->user()->can('staff'))
            @if ($contractor->email)
                <flux:modal.trigger name="renewal-email">
                    <flux:button size="sm" variant="primary" icon="mail">Send renewal email</flux:button>
                </flux:modal.trigger>
            @else
                <flux:tooltip content="No email address on record">
                    <div><flux:button size="sm" variant="primary" icon="mail" disabled>Send renewal email</flux:button></div>
                </flux:tooltip>
            @endif
        @endif
    </div>

    <flux:table bleed container:class="directors-table" class="table-compact">
        <flux:table.columns>
            <flux:table.column>Period start</flux:table.column>
            <flux:table.column>Period end</flux:table.column>
            <flux:table.column>Term</flux:table.column>
            <flux:table.column>Invoice no.</flux:table.column>
            <flux:table.column align="end">Amount (RM)</flux:table.column>
            <flux:table.column>Paid on</flux:table.column>
            <flux:table.column>Renewed by</flux:table.column>
            <flux:table.column>Status</flux:table.column>
        </flux:table.columns>

        <flux:table.rows>
            @forelse ($renewals as $renewal)
                @php $status = $renewal->status($loop->first); @endphp
                <flux:table.row :key="'renewal-'.$renewal->id" class="hover-row">
                    <flux:table.cell>{{ $renewal->starts_at->format('d M Y') }}</flux:table.cell>
                    <flux:table.cell>{{ $renewal->ends_at->format('d M Y') }}</flux:table.cell>
                    <flux:table.cell>{{ $renewal->termLabel() }}</flux:table.cell>
                    <flux:table.cell>{{ $renewal->invoice_no }}</flux:table.cell>
                    <flux:table.cell align="end" class="tabular">{{ number_format($renewal->amount, 2) }}</flux:table.cell>
                    <flux:table.cell>{{ $renewal->paid_at->format('d M Y') }}</flux:table.cell>
                    <flux:table.cell>{{ $renewal->renewed_by }}</flux:table.cell>
                    <flux:table.cell>
                        <flux:badge size="sm" :color="$statusColors[$status]" inset="top bottom">{{ ucfirst($status) }}</flux:badge>
                    </flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="8">
                        <div class="table-empty">
                            <flux:heading>No membership terms yet</flux:heading>
                            <flux:text>The membership application is still pending approval.</flux:text>
                        </div>
                    </flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>
</flux:card>

{{-- Send renewal email (renewal itself is made outside SKIM) --}}
@if ($canEmail && $contractor->email && auth()->user()->can('staff'))
    <flux:modal name="renewal-email" class="save-view-modal">
        <form wire:submit="sendRenewalEmail" class="modal-form">
            <div>
                <flux:heading size="lg">Send renewal email</flux:heading>
                <flux:text class="card-header-text">
                    Reminds the contractor to renew, with the membership expiry date and the fee for each term (1 to 12 years).
                </flux:text>
            </div>

            <div>
                <div>
                    <flux:text>To</flux:text>
                    <flux:heading>{{ $contractor->pic_name }} &lt;{{ $contractor->email }}&gt;</flux:heading>
                </div>

                <div>
                    <flux:text>Subject</flux:text>
                    <flux:heading>{{ \App\Mail\MembershipRenewalReminder::subjectFor($contractor) }}</flux:heading>
                </div>
            </div>

            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="ghost">Cancel</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary" icon="send">Send email</flux:button>
            </div>
        </form>
    </flux:modal>
@endif
