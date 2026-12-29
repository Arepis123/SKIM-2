{{-- A PLKS renewal's Tracking Log tab: the emails SKIM sent to its contractor (PermitRenewalEmail), each to read as sent,
     or to send again (one that didn't reach them, say). Nothing until there is one. --}}
@php
    $emails = $renewal->emails;
    $reading = $emailId ? $emails->firstWhere('id', $emailId) : null;
@endphp
@if ($emails->isNotEmpty())
    <flux:card size="sm">
        <flux:heading>Emails to the contractor</flux:heading>
        <flux:text class="card-header-text">Sent from SKIM, that passports are ready.</flux:text>
        <div class="item-list">
            @foreach ($emails as $email)
                <div class="item-row" wire:key="email-{{ $email->id }}">
                    <div class="item-row-text">
                        <flux:text variant="strong">{{ $email->subject }}</flux:text>
                        <flux:text size="sm">To {{ $email->sent_to }} · {{ $email->sent_at->format('d M Y, g:i a') }} · {{ $email->sent_by }} · {{ count($email->attachments) }} {{ Str::plural('file', count($email->attachments)) }}</flux:text>
                    </div>
                    <flux:button size="sm" wire:click="openEmail({{ $email->id }})">View</flux:button>
                </div>
            @endforeach
        </div>
    </flux:card>
@endif

<flux:modal name="renewal-email" class="w-full max-w-2xl">
    @if ($reading)
        <div class="modal-form">
            <div>
                <flux:heading size="lg">{{ $reading->subject }}</flux:heading>
                <flux:text class="card-header-text">Sent by {{ $reading->sent_by }} on {{ $reading->sent_at->format('d M Y, g:i a') }}.</flux:text>
            </div>

            <div class="email-facts">
                <flux:text>To</flux:text>
                <flux:text variant="strong">{{ $reading->sent_to }}</flux:text>
                @if ($reading->copied_to)
                    <flux:text>CC</flux:text>
                    <flux:text variant="strong">{{ $reading->copied_to }}</flux:text>
                @endif
                <flux:text>Files</flux:text>
                <flux:text variant="strong">{{ $reading->attachments ? collect($reading->attachments)->pluck('name')->join(', ') : 'None' }}</flux:text>
            </div>

            <div class="email-message">{{ $reading->message }}</div>

            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="filled">Close</flux:button>
                </flux:modal.close>
                @if (! $renewal->isDone() && auth()->user()->can('edit-module', 'renewal'))
                    <flux:button variant="primary" :href="route('renewals.notify-email', ['renewal' => $renewal, 'again' => $reading->id])" wire:navigate>Send again</flux:button>
                @endif
            </div>
        </div>
    @endif
</flux:modal>
