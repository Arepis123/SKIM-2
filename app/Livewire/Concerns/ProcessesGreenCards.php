<?php

namespace App\Livewire\Concerns;

use App\Models\OutsourceRenewal;
use App\Models\OutsourceRenewalWorker;
use App\Models\PermitRenewal;
use App\Models\PermitRenewalWorker;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * A renewal's page (PLKS or outsource): the green card renewal of the workers ticked was processed with CIDB, on one
 * proforma invoice (PaysForWorkers::processGreenCards). Paid with the money Finance transferred, at the step
 * gc_transferred, or by the employer, for workers no payment was requested for, at the step before it. Then their TP came
 * (PaysForWorkers::recordTp). The page has the actionDate of its steps, and validateProgress(), workerCount() and done().
 * Its form is livewire.renewals.partials.green-card-modal.
 */
trait ProcessesGreenCards
{
    /** CIDB's proforma invoice no., one for all the workers ticked: it may wait, for the payment request (PaymentRequest::addProof). */
    public string $proformaInvoice = '';

    /** The date on the TP of the workers ticked: when their green card now expires. Nullable: the date picker sends null when it is cleared. */
    public ?string $cardValidUntil = null;

    /** The renewal on this page. */
    abstract protected function greenCardRenewal(): PermitRenewal|OutsourceRenewal;

    public function processGreenCards(): void
    {
        $renewal = $this->greenCardRenewal();
        $byEmployer = $this->progressStage === $renewal->workers()->getRelated()::RESULT_STAGE;
        $workers = $this->validateProgress($byEmployer ? $this->progressStage : 'gc_transferred', 'date processed');
        $this->validate(['proformaInvoice' => ['nullable', 'string', 'max:255']], [], ['proformaInvoice' => 'proforma invoice no.']);

        $renewal->processGreenCards(auth()->user(), Carbon::parse($this->actionDate), $this->proformaInvoice, $byEmployer, $workers->pluck('id')->all());
        $this->done('renewal-green-card', 'Processed GC/TP for '.$this->workerCount($workers).'. Next: record the CIDB temporary pass.'
            .($byEmployer ? '' : ' Add the receipt to the payment request.'));
    }

    /** @return Collection<int, OutsourceRenewalWorker|PermitRenewalWorker> the workers ticked, their TP recorded with the date on it */
    private function saveTp(): Collection
    {
        $workers = $this->validateProgress('gc_processed', 'date received');
        $this->validate(['cardValidUntil' => ['required', 'date', 'after:actionDate']], [], ['cardValidUntil' => 'green card expiry date', 'actionDate' => 'date received']);

        $this->greenCardRenewal()->recordTp(auth()->user(), Carbon::parse($this->actionDate), Carbon::parse($this->cardValidUntil), $workers->pluck('id')->all());

        return $workers;
    }
}
