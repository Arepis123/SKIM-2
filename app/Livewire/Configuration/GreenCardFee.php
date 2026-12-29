<?php

namespace App\Livewire\Configuration;

use App\Livewire\Concerns\SuperAdminOnly;
use App\Models\PaymentRequest;
use App\Models\Setting;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Livewire\Component;

/**
 * Configuration > Renewal > Green Card Fee: what CLAB pays CIDB for each worker on a green card payment request
 * (PaymentRequest::setAmount()), PLKS or outsource. A change applies to requests asked for after it; those already asked
 * for keep their amounts.
 */
class GreenCardFee extends Component
{
    use SuperAdminOnly;

    public string $fee = '';

    public function mount(): void
    {
        $this->fillFromSettings();
    }

    public function save(): void
    {
        $this->validate(['fee' => ['required', 'numeric', 'gt:0', 'max:9999']], [], ['fee' => 'green card fee']);

        Setting::put(Setting::GREEN_CARD_FEE, round((float) $this->fee, 2));
        $this->fillFromSettings();

        Flux::toast(variant: 'success', text: "Green card fee saved: RM {$this->fee} a worker.");
    }

    private function fillFromSettings(): void
    {
        $this->fee = number_format(PaymentRequest::setAmount('green_card'), 2, '.', '');
    }

    public function render(): View
    {
        return view('livewire.configuration.green-card-fee');
    }
}
