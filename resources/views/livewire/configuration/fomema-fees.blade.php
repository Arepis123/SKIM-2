{{-- Configuration > Renewal > FOMEMA Fees: a FOMEMA checkup payment request's amount a worker and its fee a request --}}
<div class="config-section">
    <div>
        <flux:heading size="lg">FOMEMA Fees</flux:heading>
        <flux:text>
            What an outsource renewal's FOMEMA checkup payment request is for. A change applies to requests asked for after it: those already asked for keep their amounts.
            A FOMEMA appeal has none here, as staff key in each worker's amount by the appeal tests.
        </flux:text>
    </div>

    <flux:card>
        <form wire:submit="save" class="modal-form">
            <div class="form-grid">
                <flux:input wire:model="checkupFee" label="Checkup, a worker (RM)" type="number" min="0" step="0.01"
                    description:trailing="The FOMEMA medical checkup, for each worker on the request." />
                <flux:input wire:model="convenienceFee" label="Convenience fee, a request (RM)" type="number" min="0" step="0.01"
                    description:trailing="FOMEMA's fee on each application: once on each payment request, however many workers it is for." />
            </div>

            <div class="modal-actions">
                <flux:button type="submit" variant="primary">Save</flux:button>
            </div>
        </form>
    </flux:card>
</div>
