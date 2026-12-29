<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * One worker on a payment request, with their amount on it, and their name and passport as they were when it was asked for:
 * saved as a record of its own, so who a request pays for, and how much each, is in the Activity Logs. They are in the
 * renewal it is for (outsource_renewal_worker_id or permit_renewal_worker_id); on a PLKS FOMEMA request, asked for before
 * there is a renewal, only their record in Labour (worker_id) says who they are.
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

    /** The renewal they are in, or null: a PLKS FOMEMA request comes before it. */
    public function renewal(): OutsourceRenewal|PermitRenewal|null
    {
        return $this->permitRenewalWorker?->renewal ?? $this->outsourceRenewalWorker?->renewal;
    }

    /** The contractor they are with: "Mega Bina Sdn. Bhd.", "CLAB", or "—". */
    public function contractorName(): string
    {
        return match (true) {
            $this->permitRenewalWorker !== null => $this->permitRenewalWorker->contractorName(),
            $this->outsourceRenewalWorker !== null => $this->outsourceRenewalWorker->contractorName(),
            default => $this->paymentRequest->contractorName() ?? '—',
        };
    }

    /** The CIDB proforma invoice a green card request pays, if known. */
    public function proformaInvoice(): ?string
    {
        return $this->permitRenewalWorker?->proforma_invoice ?? $this->outsourceRenewalWorker?->proforma_invoice;
    }
}
