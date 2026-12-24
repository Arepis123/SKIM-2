<?php

namespace App\Livewire\Concerns;

use App\Models\PaymentAdvice;
use App\Models\PermitRenewal;
use App\Models\VdrBatch;
use Flux\Flux;

/**
 * Operation's payment advices, on a page in Renewal or VDR (a PLKS renewal's, a VDR batch's, or the module's list):
 * withdraw one issued in the module, with the reason, and use one issued before there was an application for the one on
 * the page. Issuing and correcting one is on a page of its own (PaymentAdvices\Form).
 */
trait ChangesPaymentAdvices
{
    /** The advice being withdrawn. */
    public ?int $withdrawAdviceId = null;

    public string $withdrawAdviceReason = '';

    public function startWithdrawAdvice(int $id): void
    {
        $this->withdrawAdviceId = $this->changeableAdvice($id)->id;
        $this->reset('withdrawAdviceReason');
        $this->resetValidation('withdrawAdviceReason');
        Flux::modal('payment-advice-withdraw')->show();
    }

    public function withdrawAdvice(): void
    {
        $advice = $this->changeableAdvice((int) $this->withdrawAdviceId);
        $this->validate(['withdrawAdviceReason' => ['required', 'string', 'max:255']], [], ['withdrawAdviceReason' => 'reason']);

        $withdrawn = $advice->withdraw(trim($this->withdrawAdviceReason), auth()->user());

        Flux::modal('payment-advice-withdraw')->close();
        Flux::toast(variant: $withdrawn ? 'success' : 'warning',
            text: $withdrawn ? "Payment advice {$advice->advice_no} withdrawn." : "Payment advice {$advice->advice_no} has been paid or withdrawn since.");
        $this->reset('withdrawAdviceId', 'withdrawAdviceReason');
    }

    /** The contractor's advice issued before there was an application is for this one. */
    protected function useAdviceFor(PermitRenewal|VdrBatch $record, int $id): void
    {
        abort_unless(auth()->user()->canEdit($record::MODULE), 403);
        $advice = $record->advicesToUse()->firstWhere('id', $id);
        abort_unless((bool) $advice, 404);

        $advice->useFor($record, auth()->user());
        $record->unsetRelation('paymentAdvices')->unsetRelation('logs');
        Flux::toast(variant: 'success', text: "Payment advice {$advice->advice_no} is used for this {$record->advisedAs()}.");
    }

    /** The advice $id, if whoever is signed in may change it in the module it was issued in. */
    private function changeableAdvice(int $id): PaymentAdvice
    {
        $advice = PaymentAdvice::with('receipt', 'subject')->findOrFail($id);
        abort_unless($advice->canBeChangedInModuleBy(auth()->user()), 403);

        return $advice;
    }
}
