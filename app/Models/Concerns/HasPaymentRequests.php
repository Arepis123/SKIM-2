<?php

namespace App\Models\Concerns;

use App\Models\PaymentRequest;
use App\Models\PaymentRequestWorker;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A worker CLAB pays for on payment requests: in a renewal (IsPaidForInRenewal), whose green card is replaced
 * (GreenCardReplacement), or in a VDR batch (VdrBatchWorker). The model has the proforma_invoice of a green card
 * processed; one that shows greenCardDetail() has gc_processed_at and gc_by_employer too.
 */
trait HasPaymentRequests
{
    /** The payment requests they are on here, each kind of them. */
    public function paymentRequests(): BelongsToMany
    {
        return $this->belongsToMany(PaymentRequest::class, 'payment_request_workers')->using(PaymentRequestWorker::class);
    }

    /** Whether a payment request for $purpose (PaymentRequest::PURPOSES) is on them, not rejected or cancelled. */
    public function hasPaymentFor(string $purpose): bool
    {
        return $this->paymentFor($purpose) !== null;
    }

    /** The latest request for $purpose not rejected or cancelled, if any. */
    public function paymentFor(string $purpose): ?PaymentRequest
    {
        return $this->paymentRequests->filter(fn (PaymentRequest $request) => $request->purpose === $purpose && ! $request->isDropped())->sortByDesc('id')->first();
    }

    /** When Finance transferred the money for their green card to the staff who asked for it, or null. */
    public function greenCardTransferredOn(): ?CarbonInterface
    {
        return $this->paymentFor('green_card')?->paid_at;
    }

    /** Where their payment for $purpose stands, while they wait for it: "Lanjutan payment in approval", say. $what: "Lanjutan payment". */
    protected function paymentLabel(string $purpose, string $what): string
    {
        return match ($this->paymentFor($purpose)?->status) {
            null => "To request {$what}",
            'draft' => ucfirst($what).' returned',
            'approved' => ucfirst($what).' to pay',
            default => ucfirst($what).' in approval',
        };
    }

    /** "PFHQP26120001234 · Processed 20 Dec 2026", "Paid by the employer"…: their green card once processed, or null. */
    public function greenCardDetail(): ?string
    {
        return $this->gc_processed_at
            ? implode(' · ', array_filter([$this->proforma_invoice, $this->gc_by_employer ? 'Paid by the employer' : 'Processed '.$this->gc_processed_at->format('d M Y')]))
            : null;
    }
}
