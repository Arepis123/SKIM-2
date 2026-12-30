{{-- PLKS and outsource renewal: the green card renewal processed with CIDB for the workers ticked (Processed GC/TP), on one
     proforma invoice, and who paid it (ProcessesGreenCards) --}}
<flux:modal name="renewal-green-card" class="save-view-modal">
    @if (in_array($progressStage, ['jim_received', 'epass_received'], true) && ($step = collect($pending)->firstWhere('stage', $progressStage)))
        <form wire:submit="processGreenCards" class="modal-form">
            <div>
                <flux:heading size="lg">Processed GC/TP</flux:heading>
                <div class="card-header-text">
                    <flux:text inline>Tick the workers processed on CIDB CIMS.</flux:text>
                    <x-info about="processing the green card">
                        <p>Record the workers of one proforma invoice at a time.</p>
                        <p>Paid CIDB with your own money? Claim it back in Payment Requests, for several applications at once. The invoice no. can be keyed in there instead.</p>
                    </x-info>
                </div>
            </div>

            @include('livewire.renewals.partials.progress-workers', ['stepWorkers' => $step['workers']])
            <flux:input wire:model="proformaInvoice" label="Proforma invoice no." badge="Optional" placeholder="e.g. PFHQP26120001234" />
            <flux:date-picker wire:model="actionDate" label="Date processed" :max="today()->toDateString()" />
            <flux:checkbox wire:model="paidByEmployer" label="Paid by the employer" description="There is nothing to claim back." />

            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="filled">Cancel</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary">Record</flux:button>
            </div>
        </form>
    @endif
</flux:modal>
