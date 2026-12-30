{{-- Configuration > Renewal > Green Card Fee: a green card payment request's amount a worker --}}
<div class="config-section">
    <div>
        <flux:heading size="lg">Green Card Fee</flux:heading>
        <flux:text>
            What a green card payment request is for, PLKS or outsource. A change applies to requests asked for after it: those already asked for keep their amounts.
        </flux:text>
    </div>

    <flux:card>
        <form wire:submit="save" class="modal-form">
            <div class="form-grid">
                <flux:input wire:model="fee" label="Green card, a worker (RM)" type="number" min="0" step="0.01"
                    description:trailing="What Finance transfer to pay CIDB with, for each worker on the request." />
            </div>

            <div class="modal-actions">
                <flux:button type="submit" variant="primary">Save</flux:button>
            </div>
        </form>
    </flux:card>
</div>
