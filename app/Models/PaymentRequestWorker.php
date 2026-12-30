<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * One worker on a payment request, with their amount on it, and their name and passport as they were when it was asked
 * for: saved as a record of its own, so who a request pays for, and how much each, is in the Activity Logs. They are in the
 * renewal it is for (outsource_renewal_worker_id or permit_renewal_worker_id); on a PLKS FOMEMA request, asked for before
 * there is a renewal, only their record in Labour (worker_id) says who they are, with the contractor they were with
 * (contractor_id) and the ref. no. of what it paid for them in e-CLAB (eclab_payment_ref).
 */
class PaymentRequestWorker extends Pivot
{
    protected $table = 'payment_request_workers';

    public $incrementing = true;

    public $timestamps = false;

    public function paymentRequest(): BelongsTo
    {
        return $this->belongsTo(PaymentRequest::class);
    }

    /** The worker in the outsource renewal it is for. */
    public function outsourceRenewalWorker(): BelongsTo
    {
        return $this->belongsTo(OutsourceRenewalWorker::class);
    }

    /** The worker in the PLKS renewal it is for. */
    public function permitRenewalWorker(): BelongsTo
    {
        return $this->belongsTo(PermitRenewalWorker::class);
    }

    /** The worker's record in Labour. */
    public function worker(): BelongsTo
    {
        return $this->belongsTo(Worker::class);
    }

    /** A PLKS FOMEMA request's: the contractor they were with when it was asked for. */
    public function contractor(): BelongsTo
    {
        return $this->belongsTo(Contractor::class)->withoutGlobalScope(Contractor::NOT_CLAB);
    }

    /** The worker in the renewal it is for, or null: a PLKS FOMEMA request comes before it. */
    public function renewalWorker(): OutsourceRenewalWorker|PermitRenewalWorker|null
    {
        return $this->permitRenewalWorker ?? $this->outsourceRenewalWorker;
    }

    /** CIDB's proforma invoice their green card was paid on, or null until it is keyed in. */
    public function proformaInvoice(): ?string
    {
        return $this->renewalWorker()?->proforma_invoice;
    }

    /** The money for their green card is transferred, and Processed GC/TP isn't recorded yet. */
    public function isGreenCardToProcess(): bool
    {
        $worker = $this->renewalWorker();

        return $worker !== null && $this->paymentRequest->isAdvance() && $this->paymentRequest->status === 'paid' && $worker->stage === $worker::RESULT_STAGE;
    }

    /** The renewal they are in, or null: a PLKS FOMEMA request comes before it. */
    public function renewal(): OutsourceRenewal|PermitRenewal|null
    {
        return $this->renewalWorker()?->renewal;
    }

    /** The contractor they are with: "Mega Bina Sdn. Bhd.", "CLAB", or "—". */
    public function contractorName(): string
    {
        return match (true) {
            $this->permitRenewalWorker !== null => $this->permitRenewalWorker->contractorName(),
            $this->outsourceRenewalWorker !== null => $this->outsourceRenewalWorker->contractorName(),
            $this->contractor !== null => $this->contractor->isClab() ? 'CLAB' : $this->contractor->name,
            default => $this->paymentRequest->contractorName() ?? '—',
        };
    }
}
