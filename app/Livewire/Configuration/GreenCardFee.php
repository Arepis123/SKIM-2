<?php

namespace App\Livewire\Configuration;

use App\Livewire\Concerns\SuperAdminOnly;
use App\Models\PaymentRequest;
use App\Models\Setting;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Livewire\Component;

/**
 * Configuration > Renewal > Green Card Fee: what CLAB pays CIDB for each worker on a green card payment request: in a
 * renewal, PLKS or outsource, or a new worker's, VDR (PaymentRequest::setAmount()), or for a card replaced outside one, by its reason
 * (GreenCardReplacement::fee()). A change applies to requests asked for after it; those already asked for keep their amounts.
 */
class GreenCardFee extends Component
{
    use SuperAdminOnly;

    /** A renewal's, a new passport or not, and a new worker's. */
    public string $fee = '';

    public string $lostFee = '';

    public string $newPassportFee = '';

    public function mount(): void
    {
        $this->fillFromSettings();
    }

    public function save(): void
    {
        $this->validate(array_fill_keys(['fee', 'lostFee', 'newPassportFee'], ['required', 'numeric', 'gt:0', 'max:9999']), [],
            ['fee' => 'renewal fee', 'lostFee' => 'lost card fee', 'newPassportFee' => 'new passport fee']);

        Setting::put(Setting::GREEN_CARD_FEE, round((float) $this->fee, 2));
        Setting::put(Setting::GREEN_CARD_LOST_FEE, round((float) $this->lostFee, 2));
        Setting::put(Setting::GREEN_CARD_NEW_PASSPORT_FEE, round((float) $this->newPassportFee, 2));
        $this->fillFromSettings();

        Flux::toast(variant: 'success', text: 'Green card fees saved.');
    }

    private function fillFromSettings(): void
    {
        $this->fee = number_format(PaymentRequest::setAmount('green_card'), 2, '.', '');
        $this->lostFee = number_format((float) Setting::valueOf(Setting::GREEN_CARD_LOST_FEE), 2, '.', '');
        $this->newPassportFee = number_format((float) Setting::valueOf(Setting::GREEN_CARD_NEW_PASSPORT_FEE), 2, '.', '');
    }

    public function render(): View
    {
        return view('livewire.configuration.green-card-fee');
    }
}
