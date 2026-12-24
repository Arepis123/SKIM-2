{{-- Withdraw a payment advice issued in Renewal or VDR, with the reason (ChangesPaymentAdvices) --}}
<flux:modal name="payment-advice-withdraw" class="save-view-modal">
    @if ($withdrawing = $withdrawAdviceId ? \App\Models\PaymentAdvice::find($withdrawAdviceId) : null)
        <form wire:submit="withdrawAdvice" class="modal-form">
            <div>
                <flux:heading size="lg">Withdraw payment advice {{ $withdrawing->advice_no }}?</flux:heading>
                <flux:text class="card-header-text">It can't be undone. Tell the contractor not to pay it. A new one can then be issued.</flux:text>
            </div>

            <flux:textarea wire:model="withdrawAdviceReason" label="Reason" rows="2" placeholder="e.g. A worker was added." />

            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="filled">Keep payment advice</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="danger">Withdraw</flux:button>
            </div>
        </form>
    @endif
</flux:modal>
