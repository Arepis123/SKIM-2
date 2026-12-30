<?php

namespace App\Livewire\Configuration;

use App\Livewire\Concerns\SuperAdminOnly;
use App\Models\PaymentRequest;
use App\Models\Setting;
use Flux\Flux;
use Livewire\Component;

/**
 * Configuration > Renewal > FOMEMA Fees: what a FOMEMA checkup payment request, of a renewal or VDR, is for, the
 * checkup a worker and FOMEMA's convenience fee on each request (PaymentRequest::setAmount(), requestFee()). A change
 * applies to requests asked for after it; those already asked for keep their amounts. An appeal's amount is keyed in
 * for each worker, so it has none here.
 */
class FomemaFees extends Component
{
    use SuperAdminOnly;

    public string $checkupFee = '';

    public string $convenienceFee = '';

    public function mount(): void
    {
        $this->fillFromSettings();
    }

    public function save(): void
    {
        $this->validate([
            'checkupFee' => ['required', 'numeric', 'gt:0', 'max:9999'],
            'convenienceFee' => ['required', 'numeric', 'min:0', 'max:999'],
        ], [], ['checkupFee' => 'checkup fee', 'convenienceFee' => 'convenience fee']);

        Setting::put(Setting::FOMEMA_CHECKUP_FEE, round((float) $this->checkupFee, 2));
        Setting::put(Setting::FOMEMA_CONVENIENCE_FEE, round((float) $this->convenienceFee, 2));
        $this->fillFromSettings();

        Flux::toast(variant: 'success', text: 'FOMEMA fees saved: a checkup is RM '.number_format(PaymentRequest::setAmount('fomema'), 2)
            .' a worker, with a RM '.number_format(PaymentRequest::requestFee('fomema'), 2).' convenience fee on each request.');
    }

    private function fillFromSettings(): void
    {
        $this->checkupFee = number_format(PaymentRequest::setAmount('fomema'), 2, '.', '');
        $this->convenienceFee = number_format(PaymentRequest::requestFee('fomema'), 2, '.', '');
    }

    public function render()
    {
        return view('livewire.configuration.fomema-fees');
    }
}
