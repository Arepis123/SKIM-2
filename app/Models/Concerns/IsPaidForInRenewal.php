<?php

namespace App\Models\Concerns;

use App\Models\PaymentRequest;
use App\Models\PaymentRequestWorker;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A worker in a renewal (PLKS or outsource) and what CLAB pays for them on the way to a new permit (PaymentRequest): the
 * Lanjutan, once they are submitted to FWCMS/JIM, and the green card, once it is processed with CIDB (the user, 29 Dec
 * 2026). One already past a step when SKIM began to ask for it goes on without it (without_lanjutan, without_gc). The
 * model has a RESULT_STAGE, the stage Immigration's result leaves a renewed worker at.
 */
trait IsPaidForInRenewal
{
    /** The payment requests they are on in this renewal, each kind of them. */
    public function paymentRequests(): BelongsToMany
    {
        return $this->belongsToMany(PaymentRequest::class, 'payment_request_workers')->using(PaymentRequestWorker::class);
    }

    /**
     * What comes next for them, a NEXT_ACTIONS key of their renewal: usually the one of their stage. The green card paid
     * for is no stage of its own (the user, 29 Dec 2026), but the TP waits for it, so it is a step here: gc_paid.
     */
    public function nextStep(): ?string
    {
        return match (true) {
            $this->stage === 'submitted' && $this->without_lanjutan => 'paid',
            $this->stage === self::RESULT_STAGE && $this->without_gc => 'gc_paid',
            $this->stage === 'gc_processed' && $this->isGreenCardPaid() => 'gc_paid',
            default => $this->stage,
        };
    }

    /** Nothing left to pay CIDB for their green card: CLAB paid it, or their employer does. */
    public function isGreenCardPaid(): bool
    {
        return $this->gc_paid_at !== null || (bool) $this->gc_by_employer;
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

    /**
     * Whether a request for $purpose can take them now: Lanjutan once submitted to FWCMS/JIM, the green card once processed
     * and not paid by their employer. Never twice for one purpose.
     */
    protected function isWaitingToBePaidFor(string $purpose): bool
    {
        return match ($purpose) {
            'lanjutan' => $this->nextStep() === 'submitted' && $this->outcome === null,
            'green_card' => $this->nextStep() === 'gc_processed',
            default => false,
        } && ! $this->hasPaymentFor($purpose);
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

    /** "PFHQP26120001234 · Paid 20 Dec 2026", "Paid by the employer"…: their green card once processed, or null. */
    public function greenCardDetail(): ?string
    {
        if (! $this->gc_processed_at) {
            return null;
        }

        return implode(' · ', array_filter([$this->proforma_invoice, match (true) {
            (bool) $this->gc_by_employer => 'Paid by the employer',
            $this->gc_paid_at !== null => 'Paid '.$this->gc_paid_at->format('d M Y'),
            default => 'Processed '.$this->gc_processed_at->format('d M Y'),
        }]));
    }
}
