{{-- PLKS and outsource renewal: the green card renewal processed with CIDB for the workers ticked (Processed GC/TP), on one
     proforma invoice, and who pays it (ProcessesGreenCards) --}}
<flux:modal name="renewal-green-card" class="save-view-modal">
    @if (in_array($progressStage, ['jim_received', 'epass_received'], true) && ($step = collect($pending)->firstWhere('stage', $progressStage)))
        <form wire:submit="processGreenCards" class="modal-form">
            <div>
                <flux:heading size="lg">Processed GC/TP</flux:heading>
                <div class="card-header-text">
                    <flux:text inline>Tick the workers processed on CIDB CIMS.</flux:text>
                    <x-info about="processing the green card">
                        <p>Record the workers of one proforma invoice at a time.</p>
                        <p>Then ask for their payment: CIDB give the TP once it is paid.</p>
                    </x-info>
                </div>
            </div>

            @include('livewire.renewals.partials.progress-workers', ['stepWorkers' => $step['workers']])
            <flux:input wire:model="proformaInvoice" label="Proforma invoice no." badge="If known" placeholder="e.g. PFHQP26120001234" />
            <flux:date-picker wire:model="actionDate" label="Date processed" :max="today()->toDateString()" />
            <flux:checkbox wire:model="paidByEmployer" label="Paid by the employer" description="They pay CIDB themselves: no payment request is needed." />

            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="filled">Cancel</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary">Record</flux:button>
            </div>
        </form>
    @endif
</flux:modal>
