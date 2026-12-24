{{-- Configuration > Finance > Receipt Fees: the rates a new receipt's amounts are worked out from --}}
<div class="config-section">
    <div>
        <flux:heading size="lg">Receipt Fees</flux:heading>
        <flux:text>
            What SKIM works the amounts on a new payment advice or receipt out from, in RM a worker before SST. Staff can still change any amount.
            A change applies to those made after it: the ones already issued keep their amounts.
            A FOMEMA checkup's price is in Renewal > FOMEMA Fees, and a contractor's registration and renewal are CLAB's membership prices.
        </flux:text>
    </div>

    <form wire:submit="save" class="application-form">
        <flux:card>
            <flux:heading>SST and insurance</flux:heading>
            <div class="form-grid card-form">
                @foreach (\App\Support\ReceiptFees::OTHER_RATES as $key => $rate)
                    <flux:input wire:key="rate-{{ $key }}" wire:model="rates.{{ $key }}" :label="$rate['label']" type="number" min="0" step="0.01" :description:trailing="$rate['note']" />
                @endforeach
            </div>
        </flux:card>

        @foreach ($this->feeGroups() as $payee => $fees)
            <flux:card wire:key="payee-{{ str($payee)->slug() }}">
                <flux:heading>{{ $payee }}</flux:heading>
                <div class="form-grid card-form">
                    @foreach ($fees as $fee => $label)
                        <flux:input wire:key="rate-{{ $fee }}" wire:model="rates.{{ $fee }}" :label="$label" type="number" min="0" step="0.01" />
                    @endforeach
                </div>
            </flux:card>
        @endforeach

        <div class="settings-actions">
            <flux:button type="submit" variant="primary">Save</flux:button>
        </div>
    </form>
</div>
