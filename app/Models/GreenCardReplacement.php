<?php

namespace App\Models;

use App\Models\Concerns\HasPaymentRequests;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A worker's green card replaced outside a renewal (the user, 30 Dec 2026): they lost it, or have a new passport (REASONS).
 * Everyone else's is dealt with where they are: a new one in VDR, a renewed one in the PLKS or outsource renewal, with a
 * new passport or not. One worker each, as legacy's were (101 workorders for 110 workers since 2019).
 *
 * It goes as a renewal's green card does. Staff ask for the money in Renewal > Payment Requests, with others or not (kind
 * "replacement"); Finance transfer it to them; they pay CIDB in CIMS (gc_processed); then the CIDB temporary pass (TP) comes
 * (completed), and its date goes on the worker's record. CIDB have stopped printing the cards for now, so the TP is the
 * end (the user, 30 Dec 2026). For a lost card the contractor pays CLAB first (contractor_payment_ref).
 */
class GreenCardReplacement extends Model
{
    use HasPaymentRequests;

    protected $guarded = [];

    /** The module (User::MODULES) its staff open. */
    public const MODULE = 'renewal';

    /** fee: the setting holding what CIDB charge, in RM (Configuration > Renewal > Green Card Fee). */
    public const REASONS = [
        'lost' => ['label' => 'Lost', 'description' => 'The worker lost the card. The contractor pays CLAB first.', 'fee' => Setting::GREEN_CARD_LOST_FEE],
        'new_passport' => ['label' => 'New passport', 'description' => 'The worker has a new passport, and no renewal under way.', 'fee' => Setting::GREEN_CARD_NEW_PASSPORT_FEE],
    ];

    public const STAGES = [
        'open' => ['label' => 'To pay CIDB', 'color' => 'amber'],
        'gc_processed' => ['label' => 'Processed GC/TP', 'color' => 'sky'],
        'completed' => ['label' => 'Completed', 'color' => 'green'],
        'cancelled' => ['label' => 'Cancelled', 'color' => 'zinc'],
    ];

    /** Still going on: the worker can't have another. */
    public const OPEN_STAGES = ['open', 'gc_processed'];

    /** Where its money is asked for, as a renewal's worker's is at theirs (IsPaidForInRenewal). */
    public const RESULT_STAGE = 'open';

    protected function casts(): array
    {
        return ['opened_at' => 'date', 'gc_processed_at' => 'date', 'tp_received_at' => 'date', 'green_card_expires_at' => 'date', 'cancelled_at' => 'date'];
    }

    public function contractor(): BelongsTo
    {
        return $this->belongsTo(Contractor::class)->withoutGlobalScope(Contractor::NOT_CLAB);
    }

    /** The worker's record in Labour. */
    public function worker(): BelongsTo
    {
        return $this->belongsTo(Worker::class);
    }

    /** The contractor they were with when it was opened: it pays for it. */
    public function currentContractor(): ?Contractor
    {
        return $this->contractor;
    }

    /** "Mega Bina Sdn. Bhd.", "CLAB", or "—". */
    public function contractorName(): string
    {
        return $this->contractor?->isClab() ? 'CLAB' : $this->contractor?->name ?? '—';
    }

    public function scopeInProgress(Builder $query): Builder
    {
        return $query->whereIn($query->qualifyColumn('stage'), self::OPEN_STAGES);
    }

    /** @return Builder<self> those whose money can be asked for: open, and on no request that isn't rejected or cancelled */
    public static function waitingForGreenCard(): Builder
    {
        return self::query()->where('stage', self::RESULT_STAGE)
            ->whereDoesntHave('paymentRequests', fn (Builder $request) => $request->whereNotIn('payment_requests.status', PaymentRequest::DROPPED_STAGES));
    }

    /** @return Builder<Worker> $contractor's workers a replacement can be opened for: any type, active or not, but one with a replacement going on */
    public static function workersOf(Contractor $contractor): Builder
    {
        return Worker::query()->where('workers.contractor_id', $contractor->id)
            ->whereNotIn('workers.id', self::query()->inProgress()->whereNotNull('worker_id')->select('worker_id'));
    }

    /**
     * Open one for each of $contractor's workers in $ids, all for the same reason.
     *
     * @param  list<int>  $ids  Labour worker IDs
     * @return Collection<int, self>
     */
    public static function openFor(User $by, Contractor $contractor, array $ids, string $reason, CarbonInterface $on, ?string $paymentRef = null, ?string $note = null): Collection
    {
        $paymentRef = trim((string) $paymentRef) ?: null;
        abort_unless(isset(self::REASONS[$reason]) && $ids !== [] && ($paymentRef !== null || ! self::contractorPaysFirst($reason, $contractor)), 400);

        return DB::transaction(function () use ($by, $contractor, $ids, $reason, $on, $paymentRef, $note) {
            // Locked first, so two people opening one for the same worker don't both see them free
            Worker::whereKey($ids)->orderBy('id')->lockForUpdate()->pluck('id');
            $workers = self::workersOf($contractor)->whereKey($ids)->orderBy('name')->orderBy('id')->get();
            abort_unless($workers->count() === count(array_unique($ids)), 400);

            return $workers->toBase()->map(fn (Worker $worker) => self::create([
                'workorder_no' => VdrWorkorder::nextWorkorderNo($on), 'contractor_id' => $contractor->id, 'worker_id' => $worker->id, 'name' => $worker->name,
                'passport_no' => (string) $worker->passport_no, 'nationality' => $worker->nationality, 'reason' => $reason, 'stage' => 'open', 'opened_at' => $on,
                'created_by' => $by->name, 'contractor_payment_ref' => $paymentRef, 'note' => trim((string) $note) ?: null,
            ]));
        });
    }

    /** Whether $contractor has to pay CLAB before one for $reason is opened: for a lost card (the user, 30 Dec 2026), unless the worker is back with CLAB. */
    public static function contractorPaysFirst(string $reason, ?Contractor $contractor): bool
    {
        return $reason === 'lost' && ! $contractor?->isClab();
    }

    public function reasonLabel(): string
    {
        return self::REASONS[$this->reason]['label'] ?? $this->reason;
    }

    /** What CIDB charge for it, in RM, as Configuration has it now: the amount a payment request starts with. */
    public function fee(): float
    {
        return (float) Setting::valueOf(self::REASONS[$this->reason]['fee']);
    }

    // ----- Where it stands -----

    /** open: to ask for the money, or wait for it. gc_transferred, no stage of its own: to pay CIDB. gc_processed: to record the TP. Null once it ended. */
    public function nextStep(): ?string
    {
        return match (true) {
            $this->stage === 'open' && $this->greenCardTransferredOn() !== null => 'gc_transferred',
            in_array($this->stage, self::OPEN_STAGES, true) => $this->stage,
            default => null,
        };
    }

    /** As a renewal worker's: "GC payment in approval", "To process GC/TP", "To record TP CIDB"; "Completed" or "Cancelled" at the end. */
    public function stageLabel(): string
    {
        return match ($this->nextStep()) {
            'open' => $this->paymentLabel('green_card', 'GC payment'),
            'gc_transferred' => 'To process GC/TP',
            'gc_processed' => 'To record TP CIDB',
            default => self::STAGES[$this->stage]['label'],
        };
    }

    public function stageColor(): string
    {
        return self::STAGES[$this->stage]['color'];
    }

    /** "PFHQP26120001234 · Processed 20 Dec 2026", "Valid until 20 Dec 2027", why it was cancelled, or null. */
    public function stageDetail(): ?string
    {
        return match ($this->stage) {
            'gc_processed' => $this->greenCardDetail(),
            'completed' => 'Valid until '.$this->green_card_expires_at->format('d M Y'),
            'cancelled' => $this->cancel_reason,
            default => null,
        };
    }

    /** Its money can be asked for now. */
    public function canAskForPayment(): bool
    {
        return $this->nextStep() === 'open' && ! $this->hasPaymentFor('green_card');
    }

    /** Before its money is asked for: a payment request still open is cancelled first. */
    public function canCancel(): bool
    {
        return $this->canAskForPayment();
    }

    /** A new payment request with this one ticked. */
    public function paymentPage(string $purpose = 'green_card'): string
    {
        return route('payment-requests.create', ['type' => 'replacement', 'for' => $purpose, 'renewal' => $this->id]);
    }

    // ----- What staff record -----

    /** CIDB is paid in CIMS, with the money transferred: on $proformaInvoice if it is keyed in, or else added later to the payment request. */
    public function processGreenCard(User $by, CarbonInterface $on, ?string $proformaInvoice): void
    {
        abort_unless($this->nextStep() === 'gc_transferred', 400);

        $this->update(['stage' => 'gc_processed', 'gc_processed_at' => $on, 'gc_processed_by' => $by->name, 'proforma_invoice' => trim((string) $proformaInvoice) ?: null]);
        $this->paymentFor('green_card')->proofAdded();
    }

    /** The CIDB temporary pass is in: the end, with $validUntil, the date on it, on the worker's record. */
    public function recordTp(User $by, CarbonInterface $on, CarbonInterface $validUntil): void
    {
        abort_unless($this->stage === 'gc_processed', 400);

        DB::transaction(function () use ($by, $on, $validUntil) {
            $this->update(['stage' => 'completed', 'tp_received_at' => $on, 'tp_received_by' => $by->name, 'green_card_expires_at' => $validUntil]);
            $this->worker?->update(['green_card_expires_at' => $validUntil]);
        });
    }

    public function cancel(User $by, string $reason): void
    {
        DB::transaction(function () use ($by, $reason) {
            // Under the lock its payment is asked for with (PaymentRequest::askForGreenCards)
            self::whereKey($this->id)->lockForUpdate()->pluck('id');
            abort_unless($this->refresh()->canCancel(), 400);

            $this->update(['stage' => 'cancelled', 'cancelled_at' => today(), 'cancelled_by' => $by->name, 'cancel_reason' => trim($reason)]);
        });
    }
}
