{{-- Configuration > Renewal > Green Card Fee: a green card payment request's amount a worker, in a renewal, for a new worker (VDR) or for a card replaced --}}
<div class="config-section">
    <div>
        <flux:heading size="lg">Green Card Fee</flux:heading>
        <flux:text>
            What Finance transfer to pay CIDB with, for each worker on a green card payment request. A change applies to requests asked for after it.
        </flux:text>
    </div>

    <flux:card>
        <form wire:submit="save" class="modal-form">
            <div class="form-grid">
                <flux:input wire:model="fee" label="Renewal or new worker (RM)" type="number" min="0" step="0.01"
                    description:trailing="PLKS or outsource, with a new passport or not, and VDR." />
                <flux:input wire:model="lostFee" label="Lost card (RM)" type="number" min="0" step="0.01"
                    description:trailing="Replaced from Renewal > Green Card." />
                <flux:input wire:model="newPassportFee" label="New passport, no renewal (RM)" type="number" min="0" step="0.01"
                    description:trailing="Replaced from Renewal > Green Card." />
            </div>

            <div class="modal-actions">
                <flux:button type="submit" variant="primary">Save</flux:button>
            </div>
        </form>
    </flux:card>
</div>
