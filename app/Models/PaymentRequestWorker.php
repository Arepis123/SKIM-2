<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * One worker on a payment request, with their amount on it, and their name and passport as they were when it was asked
 * for: saved as a record of its own, so who a request pays for, and how much each, is in the Activity Logs. They are in the
 * renewal or VDR batch it is for (outsource_renewal_worker_id, permit_renewal_worker_id or vdr_batch_worker_id), or the
 * green card replacement (green_card_replacement_id), which is one worker's; on a PLKS FOMEMA request, asked for before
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

    /**
     * Those on a PLKS FOMEMA request for $purpose that still counts: not paid yet, or paid in the last
     * PaymentRequest::PAID_MONTHS months for a renewal still to come. Permits are renewed a year at a time, so last year's
     * can be less than a year old when the next is due.
     */
    public function scopeCurrentFomema(Builder $query, string $purpose): Builder
    {
        return $query->whereHas('paymentRequest', fn (Builder $request) => $request->where('kind', 'plks')->where('purpose', $purpose)
            ->where(fn (Builder $q) => $q->whereIn('status', PaymentRequest::OPEN_STAGES)
                ->orWhere(fn (Builder $q) => $q->where('status', 'paid')->whereNotExists(self::renewedSince())
                    ->whereDate('paid_at', '>=', today()->subMonthsNoOverflow(PaymentRequest::PAID_MONTHS)->toDateString()))));
    }

    /**
     * For a query of lines and their requests: the worker's PLKS renewed after the request was made, and by $until if
     * given. A FOMEMA request is for one renewal, so it is used up.
     */
    public static function renewedSince(?CarbonInterface $until = null): Closure
    {
        return fn (QueryBuilder $query) => $query->from('permit_renewal_workers as renewed')
            ->whereColumn('renewed.worker_id', 'payment_request_workers.worker_id')->where('renewed.outcome', 'renewed')
            ->whereColumn('renewed.jim_received_at', '>=', 'payment_requests.created_at')
            ->when($until, fn (QueryBuilder $q) => $q->where('renewed.jim_received_at', '<=', $until->toDateString()));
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

    /** The green card replacement it is for. */
    public function greenCardReplacement(): BelongsTo
    {
        return $this->belongsTo(GreenCardReplacement::class);
    }

    /** The worker in the VDR batch it is for. */
    public function vdrBatchWorker(): BelongsTo
    {
        return $this->belongsTo(VdrBatchWorker::class);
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

    /** The worker in the renewal or VDR batch it is for, or their green card replacement; or null: a PLKS FOMEMA request comes before the renewal. */
    public function renewalWorker(): OutsourceRenewalWorker|PermitRenewalWorker|GreenCardReplacement|VdrBatchWorker|null
    {
        return $this->permitRenewalWorker ?? $this->outsourceRenewalWorker ?? $this->greenCardReplacement ?? $this->vdrBatchWorker;
    }

    /** CIDB's proforma invoice their green card was paid on, or null until it is keyed in. */
    public function proformaInvoice(): ?string
    {
        return $this->renewalWorker()?->proforma_invoice;
    }

    /** The invoice is still to be keyed in: but not for a VDR worker who left, whose green card will not come. */
    public function isInvoiceToCome(): bool
    {
        return $this->proformaInvoice() === null && $this->vdrBatchWorker?->no_green_card_at === null;
    }

    /** The money for their green card is transferred, and Processed GC/TP isn't recorded yet. */
    public function isGreenCardToProcess(): bool
    {
        $worker = $this->renewalWorker();

        return $worker !== null && $this->paymentRequest->isAdvance() && $this->paymentRequest->status === 'paid'
            && ($worker instanceof VdrBatchWorker ? $worker->isAtGreenCard() : $worker->stage === $worker::RESULT_STAGE);
    }

    /** The renewal or VDR batch they are in, or their green card replacement; or null: a PLKS FOMEMA request comes before the renewal. */
    public function renewal(): OutsourceRenewal|PermitRenewal|GreenCardReplacement|VdrBatch|null
    {
        $worker = $this->renewalWorker();

        return match (true) {
            $worker instanceof GreenCardReplacement => $worker,
            $worker instanceof VdrBatchWorker => $worker->batch,
            default => $worker?->renewal,
        };
    }

    /** The contractor they are with: "Mega Bina Sdn. Bhd.", "CLAB", or "—". */
    public function contractorName(): string
    {
        return match (true) {
            $this->renewalWorker() !== null => $this->renewalWorker()->contractorName(),
            $this->contractor !== null => $this->contractor->isClab() ? 'CLAB' : $this->contractor->name,
            default => $this->paymentRequest->contractorName() ?? '—',
        };
    }
}
