<?php

namespace App\Livewire\Configuration;

use App\Livewire\Concerns\SuperAdminOnly;
use App\Support\ReceiptFees as Fees;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Livewire\Component;

/**
 * Configuration > Finance > Receipt Fees: the rates SKIM works a new receipt's amounts out from (App\Support\ReceiptFees),
 * so much a worker, with SST and what insurance premiums are worked out from. A change applies to receipts made after
 * it: those already issued keep their amounts. A fee with no set amount has none here, as staff key it in.
 */
class ReceiptFees extends Component
{
    use SuperAdminOnly;

    /** @var array<string, string> by fee, and Fees::OTHER_RATES key */
    public array $rates = [];

    public function mount(): void
    {
        $this->fillFromSettings();
    }

    /** @return array<string, array<string, string>> the fees with a rate that are still charged, under whom each is paid to: payee => fee => label */
    public function feeGroups(): array
    {
        $groups = [];
        foreach (Fees::all() as $fee => $about) {
            if (isset($about['rate']) && Fees::isCharged($fee)) {
                $groups[Fees::payeeLabel($fee)][$fee] = $about['label'];
            }
        }

        return $groups;
    }

    public function save(): void
    {
        $rules = $names = [];
        foreach (array_keys(Fees::startingRates()) as $key) {
            $rules["rates.{$key}"] = ['required', 'numeric', 'decimal:0,2', 'min:0', str_ends_with($key, '_percent') ? 'max:100' : 'max:99999'];
            $names["rates.{$key}"] = isset(Fees::OTHER_RATES[$key]) ? Fees::OTHER_RATES[$key]['label'] : Fees::label($key);
        }
        $this->validate($rules, [], $names);

        Fees::setRates(array_map(fn (mixed $rate): float => (float) $rate, $this->rates));
        $this->fillFromSettings();
        Flux::toast(variant: 'success', text: 'Receipt fees saved. New receipts use them.');
    }

    private function fillFromSettings(): void
    {
        $fees = Fees::current();
        $this->rates = collect(Fees::startingRates())->map(fn (float $rate, string $key): string => number_format($fees->rate($key), 2, '.', ''))->all();
    }

    public function render(): View
    {
        return view('livewire.configuration.receipt-fees');
    }
}
