<?php

namespace App\Livewire\Configuration;

use App\Livewire\Concerns\SuperAdminOnly;
use App\Models\ListOption;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * Configuration > Finance > Fees by Country: JIM's visa fee, and the security deposit the Insurance Guarantee's premium is
 * a percentage of, for workers of each nationality (App\Support\ReceiptFees). Kept on each value in Labour >
 * Nationalities, as Cancel Permit fees are, so a renamed nationality keeps them. Started from legacy's rates. Staff key
 * the amount in for a nationality without one.
 */
class CountryFees extends Component
{
    use SuperAdminOnly;

    /** The nationality being changed. */
    public ?int $editingId = null;

    public string $visaFee = '';

    public string $securityDeposit = '';

    /**
     * Every nationality, hidden ones too, in Nationalities' order.
     *
     * @return Collection<int, ListOption>
     */
    #[Computed]
    public function nationalities(): Collection
    {
        return ListOption::inList('nationalities')->get();
    }

    #[Computed]
    public function editing(): ?ListOption
    {
        return $this->editingId ? $this->nationalities->firstWhere('id', $this->editingId) : null;
    }

    public function startEdit(int $id): void
    {
        $nationality = $this->nationalities->firstWhere('id', $id);
        abort_unless($nationality, 404);

        $this->resetValidation();
        $this->editingId = $nationality->id;
        $this->visaFee = (string) $nationality->visa_fee;
        $this->securityDeposit = (string) $nationality->security_deposit;
        Flux::modal('country-fee')->show();
    }

    /** Saves both, or takes away one left blank. */
    public function save(): void
    {
        $nationality = $this->editing;
        abort_unless($nationality, 404);

        $rules = ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:99999'];
        $this->validate(['visaFee' => $rules, 'securityDeposit' => $rules], [], ['visaFee' => 'visa fee', 'securityDeposit' => 'security deposit']);

        $nationality->update([
            'visa_fee' => trim($this->visaFee) === '' ? null : $this->visaFee,
            'security_deposit' => trim($this->securityDeposit) === '' ? null : $this->securityDeposit,
        ]);

        Flux::modal('country-fee')->close();
        Flux::toast(variant: 'success', text: "{$nationality->value}'s fees saved. New receipts use them.");
        $this->reset('editingId', 'visaFee', 'securityDeposit');
        unset($this->nationalities, $this->editing);
    }

    public function render(): View
    {
        return view('livewire.configuration.country-fees');
    }
}
