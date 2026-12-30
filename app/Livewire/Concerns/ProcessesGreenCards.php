<?php

namespace App\Livewire\Concerns;

use App\Models\OutsourceRenewal;
use App\Models\PermitRenewal;
use Illuminate\Support\Carbon;

/**
 * A renewal's page (PLKS or outsource): the green card renewal of the workers ticked was processed with CIDB, on one
 * proforma invoice, and who paid it (PaysForWorkers::processGreenCards). The page has the actionDate of its steps, and
 * validateProgress(), workerCount() and done(). Its form is livewire.renewals.partials.green-card-modal.
 */
trait ProcessesGreenCards
{
    /** CIDB's proforma invoice no., one for all the workers ticked: it may wait for the claim (PaymentRequest::claimGreenCards). */
    public string $proformaInvoice = '';

    /** The employer paid CIDB: there is nothing to claim back. */
    public bool $paidByEmployer = false;

    /** The renewal on this page. */
    abstract protected function greenCardRenewal(): PermitRenewal|OutsourceRenewal;

    public function processGreenCards(): void
    {
        $renewal = $this->greenCardRenewal();
        $workers = $this->validateProgress($renewal->workers()->getRelated()::RESULT_STAGE, 'date processed');
        $this->validate(['proformaInvoice' => ['nullable', 'string', 'max:255']], [], ['proformaInvoice' => 'proforma invoice no.']);

        $renewal->processGreenCards(auth()->user(), Carbon::parse($this->actionDate), $this->proformaInvoice, $this->paidByEmployer, $workers->pluck('id')->all());
        $this->done('renewal-green-card', 'Processed GC/TP for '.$this->workerCount($workers).'. Next: record the CIDB temporary pass.'
            .($this->paidByEmployer ? '' : ' Claim back what you paid in Payment Requests.'));
    }
}
