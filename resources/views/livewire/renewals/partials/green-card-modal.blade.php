{{-- PLKS and outsource renewal: the green card renewal processed with CIDB for the workers ticked (Processed GC/TP), on one
     proforma invoice, paid with the money transferred, or by the employer (ProcessesGreenCards) --}}
<flux:modal name="renewal-green-card" class="save-view-modal">
    @php $byEmployer = $progressStage !== 'gc_transferred'; @endphp
    @if (in_array($progressStage, ['jim_received', 'epass_received', 'gc_transferred'], true) && ($step = collect($pending)->firstWhere('stage', $progressStage)))
        <form wire:submit="processGreenCards" class="modal-form">
            <div>
                <flux:heading size="lg">{{ $byEmployer ? 'Processed GC/TP, paid by the employer' : 'Processed GC/TP' }}</flux:heading>
                <div class="card-header-text">
                    <flux:text inline>{{ $byEmployer ? 'Tick the workers whose employer paid CIDB.' : 'Tick the workers processed and paid in CIMS.' }}</flux:text>
                    <x-info about="processing the green card">
                        <p>Record the workers of one proforma invoice at a time.</p>
                        @if ($byEmployer)
                            <p>No green card payment is requested for them.</p>
                        @else
                            <p>The invoice no. can wait: add it to the payment request later, with the receipt.</p>
                        @endif
                    </x-info>
                </div>
            </div>

            @include('livewire.renewals.partials.progress-workers', ['stepWorkers' => $step['workers']])
            <flux:input wire:model="proformaInvoice" label="Proforma invoice no." badge="Optional" placeholder="e.g. PFHQP26120001234" />
            <flux:date-picker wire:model="actionDate" label="Date processed" :max="today()->toDateString()" />

            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="filled">Cancel</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary">Record</flux:button>
            </div>
        </form>
    @endif
</flux:modal>
