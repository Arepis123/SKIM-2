<?php

namespace App\Models;

use App\Models\Concerns\GoesForApproval;
use App\Notifications\PaymentRequestNotice;
use App\Support\ReceiptFees;
use App\Support\StatusLists;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * A payment request (the legacy "Payment request form for Immigration"): what CLAB pays out for the workers of its
 * renewals, asked for in Renewal > Payment Requests. (What a contractor pays CLAB is a payment advice.) It is for one kind
 * of renewal (KINDS) and one purpose (PURPOSES; the user, 29 Dec 2026):
 *
 * - FOMEMA, a checkup or an appeal. An outsource renewal's workers, once it is started there; for a PLKS renewal, before
 *   there is one, Normal workers of one contractor or several (the user, 30 Dec 2026). Each contractor pays for its own
 *   first, in the e-CLAB portal, whether it then renews at the counter or in e-CLAB (the user, 30 Dec 2026). So such a
 *   request needs the ref. no. of that payment, kept with each worker on it (eclab_payment_ref).
 * - Lanjutan, the permit extension, for workers submitted to FWCMS/JIM.
 * - Green card, money in advance (isAdvance(); the user, 30 Dec 2026): staff ask for it once the permits are renewed, for the
 *   workers of several applications at once (askForGreenCards()). Finance transfer it to them, they pay CIDB in CIMS
 *   (Processed GC/TP), then give the proforma invoice and the receipt (addProof()). Paid here means
 *   transferred: until both are in, the receipt is to come (isReceiptToCome()), but the TP doesn't wait for it.
 *
 * An outsource request is for the workers of one renewal, but for green cards; a PLKS one, or one for green cards, can be
 * for those of several.
 * A checkup and a green card are a set amount a worker, kept in Configuration > Renewal, a checkup with a convenience fee
 * a request; an appeal is each worker's own amount, by the tests FOMEMA ask for, and so is a PLKS Lanjutan, by their
 * nationality and year (lanjutanAmount()); an outsource Lanjutan is one amount a worker, keyed in. Each worker's amount is
 * kept with them on the request (PaymentRequestWorker), the fee on the request. One request is at most LIMIT (CLAB's
 * rule), so the workers are split over as many as it takes (split()); a worker is never on two open requests for one
 * purpose. Every approval is in SKIM, with no printed sign-off (the user, 19 Dec 2026): asking for one sends it to its
 * purpose's approval steps (GoesForApproval; Configuration > Approval Steps has a kind of payment for each). At first
 * FOMEMA and green cards are approved by Finance, Lanjutan by Operation, Finance, HOU Operation (the form's General
 * Manager) and the CEO. One returned for correction is sent again as it is, or cancelled for another; one rejected ends
 * like one cancelled. Once approved, Finance pay it, and those on the Mark as paid list mark it paid
 * (StatusLists), which moves the workers of a Lanjutan one on (PaysForWorkers).
 */
class PaymentRequest extends Model
{
    use GoesForApproval;

    protected $guarded = [];

    /** The module (User::MODULES) its staff open. */
    public const MODULE = 'renewal';

    /** The most one payment request may be for, in RM (the user, 19 Dec 2026). */
    public const LIMIT = 50000;

    /** The kind of renewal its workers are in, or are paid for ahead of. */
    public const KINDS = ['plks' => 'PLKS', 'outsource' => 'Outsource'];

    /**
     * amount: 'set' (SET_AMOUNTS, with REQUEST_FEES), 'each' (a worker's own) or 'same' (one amount a worker, keyed in);
     * a PLKS Lanjutan is each worker's own too (amountsVary()). choice: a FOMEMA payment's kind (FOMEMA_PURPOSES).
     */
    public const PURPOSES = [
        'fomema' => ['label' => 'FOMEMA checkup', 'choice' => 'Checkup', 'description' => 'The FOMEMA medical checkup, paid to FOMEMA', 'amount' => 'set'],
        'fomema_appeal' => ['label' => 'FOMEMA appeal', 'choice' => 'Appeal', 'description' => 'An appeal checkup for workers FOMEMA found unfit', 'amount' => 'each'],
        'lanjutan' => ['label' => 'Lanjutan', 'description' => 'The permit extension, paid to Immigration by FPX on FWCMS', 'amount' => 'same'],
        'green_card' => ['label' => 'Green card', 'description' => 'The green card renewal: the money is transferred to you, to pay CIDB in CIMS', 'amount' => 'set'],
    ];

    /** The setting holding the amount a worker, in RM, of a purpose whose amount is set (Configuration > Renewal > FOMEMA Fees, Green Card Fee). */
    public const SET_AMOUNTS = ['fomema' => Setting::FOMEMA_CHECKUP_FEE, 'green_card' => Setting::GREEN_CARD_FEE];

    /** The setting holding the fee on each request, in RM: FOMEMA's convenience fee on a checkup application (Configuration > Renewal > FOMEMA Fees). */
    public const REQUEST_FEES = ['fomema' => Setting::FOMEMA_CONVENIENCE_FEE];

    /** The amount a worker until one is keyed in; after that, the last one keyed in. Legacy's Lanjutan requests were RM 2,055 a worker. */
    public const DEFAULT_AMOUNTS = ['lanjutan' => 2055];

    /** The purposes paid to FOMEMA: their workers are often one contractor's at a time, and for a PLKS renewal the contractor pays first. */
    public const FOMEMA_PURPOSES = ['fomema', 'fomema_appeal'];

    /** What a worker waiting for their green card payment is shown and kept with: their renewal and contractor. */
    public const GREEN_CARD_WITH = [
        PermitRenewalWorker::class => ['renewal.contractor'],
        OutsourceRenewalWorker::class => ['renewal', 'contractor', 'labourWorker.contractor'],
    ];

    /** A worker paid for this many months back or less is marked so when FOMEMA is asked for again (latestFomemaFor()). */
    public const PAID_MONTHS = 12;

    public const STAGES = [
        'draft' => ['label' => 'Returned', 'color' => 'red'],
        'in_approval' => ['label' => 'In approval', 'color' => 'amber'],
        'approved' => ['label' => 'Approved, to pay', 'color' => 'teal'],
        'paid' => ['label' => 'Paid', 'color' => 'green'],
        'rejected' => ['label' => 'Rejected', 'color' => 'red'],
        'cancelled' => ['label' => 'Cancelled', 'color' => 'zinc'],
    ];

    /** What a green card request is at once its money is transferred, until the proforma invoices and the receipt are in; then it is completed. */
    public const RECEIPT_TO_COME = 'Receipt to come';

    /** A request in these is still open: its workers can't be on another for the purpose. */
    public const OPEN_STAGES = ['draft', 'in_approval', 'approved'];

    /** A request in these ended without being paid: as if it was never asked for, so its workers can be on another. */
    public const DROPPED_STAGES = ['rejected', 'cancelled'];

    protected function casts(): array
    {
        return ['amount_per_worker' => 'decimal:2', 'fee' => 'decimal:2', 'total_amount' => 'decimal:2', 'paid_at' => 'date', 'cancelled_at' => 'date'];
    }

    /** The outsource renewal it is for; a PLKS one, or one for green cards, is for those of its workers (renewals()). */
    public function renewal(): BelongsTo
    {
        return $this->belongsTo(OutsourceRenewal::class, 'outsource_renewal_id');
    }

    /** The contractor whose workers it is for, when they are all one contractor's (CLAB included). */
    public function contractor(): BelongsTo
    {
        return $this->belongsTo(Contractor::class)->withoutGlobalScope(Contractor::NOT_CLAB);
    }

    /** "Mega Bina Sdn. Bhd.", "CLAB", or null for workers of more than one contractor. */
    public function contractorName(): ?string
    {
        return $this->contractor?->isClab() ? 'CLAB' : $this->contractor?->name;
    }

    /** @return Collection<int, string> the ref. nos. of what the contractors of a PLKS FOMEMA request paid for it in e-CLAB: none for any other */
    public function eclabPaymentRefs(): Collection
    {
        return $this->lines->pluck('eclab_payment_ref')->filter()->unique()->sort()->values();
    }

    /** Its workers, by name, each with their amount on it. */
    public function lines(): HasMany
    {
        return $this->hasMany(PaymentRequestWorker::class)->orderBy('name')->orderBy('id')->chaperone('paymentRequest');
    }

    /** Who asked for it: the money for green cards goes to them. */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_user_id');
    }

    /** CIDB's receipts for the green cards paid with it, in the order they were uploaded. */
    public function files(): HasMany
    {
        return $this->hasMany(PaymentRequestFile::class)->orderBy('id')->chaperone('paymentRequest');
    }

    /** An outsource request's workers as they are in the renewal, each with their amount on the request (pivot->amount). */
    public function workers(): BelongsToMany
    {
        return $this->belongsToMany(OutsourceRenewalWorker::class, 'payment_request_workers')->using(PaymentRequestWorker::class)->withPivot('amount')->orderBy('outsource_renewal_workers.name');
    }

    /** @return list<int> the IDs of its workers in their renewals (OutsourceRenewalWorker, or PermitRenewalWorker) */
    public function renewalWorkerIds(): array
    {
        return $this->lines->pluck($this->isPlks() ? 'permit_renewal_worker_id' : 'outsource_renewal_worker_id')->filter()->values()->all();
    }

    /** @return Collection<int, OutsourceRenewal|PermitRenewal> the renewals its workers are in: none for a PLKS FOMEMA one */
    public function renewals(): Collection
    {
        return $this->renewal ? collect([$this->renewal])
            : $this->loadMissing('lines.permitRenewalWorker.renewal', 'lines.outsourceRenewalWorker.renewal')->lines
                ->map(fn (PaymentRequestWorker $line) => $line->renewal())->filter()->unique('id')->values();
    }

    public function isPlks(): bool
    {
        return $this->kind === 'plks';
    }

    public function kindLabel(): string
    {
        return self::KINDS[$this->kind] ?? $this->kind;
    }

    public function isForFomema(): bool
    {
        return in_array($this->purpose, self::FOMEMA_PURPOSES, true);
    }

    /** Money transferred to who asks, for them to pay with: green cards, always. */
    public function isAdvance(): bool
    {
        return $this->purpose === 'green_card';
    }

    /**
     * What a list of requests shows: their workers, contractor, renewals and approval.
     *
     * @return list<string>
     */
    public static function forList(): array
    {
        return ['contractor', 'renewal', 'files', 'lines.permitRenewalWorker.renewal', 'lines.outsourceRenewalWorker.renewal',
            ...array_map(fn (string $relation) => "approvalRequest.{$relation}", ApprovalRequest::WITH_APPROVERS)];
    }

    /** Requests for one contractor's workers, alone or with others': as they were asked for, or as the renewals have them. */
    public function scopeForContractor(Builder $query, int $contractorId): Builder
    {
        return $query->where(fn (Builder $q) => $q->where('payment_requests.contractor_id', $contractorId)
            ->orWhereHas('lines', fn (Builder $line) => $line->where('payment_request_workers.contractor_id', $contractorId)
                ->orWhereHas('permitRenewalWorker.renewal', fn (Builder $renewal) => $renewal->where('contractor_id', $contractorId))
                ->orWhereHas('outsourceRenewalWorker', fn (Builder $worker) => $worker->where('contractor_id', $contractorId)
                    ->orWhereHas('labourWorker', fn (Builder $labour) => $labour->where('contractor_id', $contractorId)))));
    }

    /** Requests approved and to pay, for $user to mark paid: on the Mark as paid list, or a Super Admin. */
    public function scopeToPayBy(Builder $query, User $user): Builder
    {
        return StatusLists::allows('payment.mark_paid', $user) ? $query->where('payment_requests.status', 'approved') : $query->whereRaw('1 = 0');
    }

    /** Green card requests whose money was transferred, still without a receipt, or the proforma invoice of every worker (isReceiptToCome()). */
    public function scopeReceiptToCome(Builder $query): Builder
    {
        return $query->where('payment_requests.purpose', 'green_card')->where('payment_requests.status', 'paid')
            ->where(fn (Builder $q) => $q->whereDoesntHave('files')
                ->orWhereHas('lines.permitRenewalWorker', fn (Builder $worker) => $worker->whereNull('proforma_invoice'))
                ->orWhereHas('lines.outsourceRenewalWorker', fn (Builder $worker) => $worker->whereNull('proforma_invoice')));
    }

    /** Those of them $user asked for, so gives the invoice and the receipt for. */
    public function scopeReceiptToComeFrom(Builder $query, User $user): Builder
    {
        return $user->canEdit(self::MODULE) ? $query->receiptToCome()->where('payment_requests.requested_user_id', $user->id) : $query->whereRaw('1 = 0');
    }

    /** Requests in approval that wait for $user's decision, as an approver or their stand-in. */
    public function scopeWaitingForDecisionBy(Builder $query, User $user): Builder
    {
        return $query->where('payment_requests.status', 'in_approval')
            ->whereHas('approvalRequests', fn (Builder $request) => $request->waitingForDecisionBy($user));
    }

    /** "PR-2612-00001": the next number this month. */
    public static function nextReferenceNo(?CarbonInterface $on = null): string
    {
        $prefix = 'PR-'.($on ?? now())->format('ym').'-';
        $last = static::where('reference_no', 'like', $prefix.'%')->max('reference_no');
        $next = $last ? (int) substr($last, -5) + 1 : 1;

        return $prefix.str_pad((string) $next, 5, '0', STR_PAD_LEFT);
    }

    /** The setting that remembers the last amount a worker keyed in for $purpose. */
    public static function amountSetting(string $purpose): string
    {
        return "payment_request.amount.{$purpose}";
    }

    /** The amount a worker to offer for $purpose: the last keyed in, or DEFAULT_AMOUNTS. */
    public static function defaultAmount(string $purpose): ?float
    {
        $amount = Setting::valueOf(self::amountSetting($purpose)) ?? self::DEFAULT_AMOUNTS[$purpose] ?? null;

        return $amount !== null ? (float) $amount : null;
    }

    /** The amount a worker of $purpose when it is set (SET_AMOUNTS, as Configuration has it now), else null: it is keyed in. */
    public static function setAmount(string $purpose): ?float
    {
        return isset(self::SET_AMOUNTS[$purpose]) ? (float) Setting::valueOf(self::SET_AMOUNTS[$purpose]) : null;
    }

    /** The fee on each request for $purpose (REQUEST_FEES, as Configuration has it now), or 0. */
    public static function requestFee(string $purpose): float
    {
        return isset(self::REQUEST_FEES[$purpose]) ? (float) Setting::valueOf(self::REQUEST_FEES[$purpose]) : 0.0;
    }

    /** Whether each worker's amount for $purpose is their own: a FOMEMA appeal, and Lanjutan on a PLKS request (a KINDS key). */
    public static function amountsVary(string $purpose, string $kind = 'outsource'): bool
    {
        return (self::PURPOSES[$purpose]['amount'] ?? null) === 'each' || ($purpose === 'lanjutan' && $kind === 'plks');
    }

    /**
     * What Immigration charge to renew a worker's permit for a year, in RM, as Configuration > Finance has the fees now:
     * the PLKS, processing, the visa of their nationality and the levy, higher from year 11, with the pass for each worker
     * of a Special Pass renewal (the user, 29 Dec 2026). Null when SKIM can't tell: no visa fee for the nationality, or the
     * year of renewal isn't known. Staff can change it on the request.
     */
    public static function lanjutanAmount(?string $nationality, ?int $year, bool $specialPass = false): ?float
    {
        $fees = ReceiptFees::current();
        $visa = $fees->suggest('jim_visa', 1, $nationality);

        return $visa === null || $year === null ? null : round($fees->rate('jim_plks') + $fees->rate('jim_fees') + (float) $visa['amount']
            + $fees->rate($year > 10 ? ReceiptFees::FROM_YEAR_11['jim_levy'] : 'jim_levy') + ($specialPass ? $fees->rate('jim_special_pass') : 0), 2);
    }

    /**
     * The workers' amounts split over requests: in order, as many on one as keep it, with $fee, within LIMIT.
     *
     * @param  array<int|string, float>  $amounts  each worker's amount, by any key
     * @return list<list<int|string>> the keys of $amounts on each request
     */
    public static function split(array $amounts, float $fee): array
    {
        $requests = [];
        $keys = [];
        $total = $fee;
        foreach ($amounts as $key => $amount) {
            if ($keys !== [] && round($total + $amount, 2) > self::LIMIT) {
                $requests[] = $keys;
                $keys = [];
                $total = $fee;
            }
            $keys[] = $key;
            $total += $amount;
        }

        return $keys === [] ? $requests : [...$requests, $keys];
    }

    // ----- Asking for one -----

    /**
     * Ask for a payment of $purpose, as many requests as LIMIT takes, each sent for approval at once. $workers gives those
     * asked for who can be on one now, locked so that no one else asks for them meanwhile: all of them, or a 400. A request
     * whose workers are all one contractor's keeps the contractor.
     *
     * @param  array<int|string, float|string|null>  $amounts  each worker's amount by ID, whatever it says where the amount is set
     * @param  Closure(list<int>): Collection<int, OutsourceRenewalWorker|PermitRenewalWorker|Worker>  $workers  given the IDs
     * @param  array<string, mixed>  $details  more of the request's columns
     * @param  array<int, array<string, mixed>>  $lines  more columns of each worker on it (PaymentRequestWorker), by ID
     * @return Collection<int, PaymentRequest>
     */
    public static function ask(User $by, string $kind, string $purpose, array $amounts, Closure $workers, array $details = [], array $lines = []): Collection
    {
        abort_unless(isset(self::KINDS[$kind], self::PURPOSES[$purpose]) && $amounts !== [], 400);
        $set = self::setAmount($purpose);
        $fee = self::requestFee($purpose);
        $amounts = collect($amounts)->mapWithKeys(fn ($amount, $id) => [(int) $id => round((float) ($set ?? $amount), 2)]);
        $varies = self::amountsVary($purpose, $kind);
        abort_unless($amounts->every(fn (float $amount) => $amount > 0 && $amount + $fee <= self::LIMIT) && ($varies || $amounts->unique()->count() === 1), 400);

        $requests = DB::transaction(function () use ($by, $kind, $purpose, $amounts, $workers, $details, $lines, $fee, $varies, $set) {
            $found = $workers($amounts->keys()->all())->keyBy('id');
            abort_unless($found->count() === $amounts->count(), 400);
            if (! $varies && $set === null) {
                Setting::put(self::amountSetting($purpose), $amounts->first());
            }

            $amounts = $found->map(fn (Model $worker) => $amounts[$worker->id])->all();

            return collect(self::split($amounts, $fee))
                ->map(fn (array $ids) => self::open($by, $found->only($ids)->values(), array_intersect_key($amounts, array_flip($ids)),
                    ['kind' => $kind, 'purpose' => $purpose, 'fee' => $fee] + $details, $lines))->values();
        });

        $requests->each(fn (self $request) => $request->sendForApproval($by));

        return $requests;
    }

    /**
     * One request, for these workers at these amounts, by worker ID, with more columns of each.
     *
     * @param  Collection<int, OutsourceRenewalWorker|PermitRenewalWorker|Worker>  $workers
     * @param  array<int, float>  $amounts
     * @param  array<string, mixed>  $details
     * @param  array<int, array<string, mixed>>  $lines
     */
    private static function open(User $by, Collection $workers, array $amounts, array $details, array $lines): self
    {
        $contractors = $workers->map(fn (Model $worker) => $worker instanceof Worker ? $worker->contractor_id : $worker->currentContractor()?->id)->unique();

        $request = static::create([
            'reference_no' => self::nextReferenceNo(),
            'contractor_id' => $contractors->count() === 1 ? $contractors->first() : null,
            'amount_per_worker' => count(array_unique($amounts)) === 1 ? reset($amounts) : null,
            'workers_count' => $workers->count(),
            'total_amount' => round(array_sum($amounts) + $details['fee'], 2),
            'status' => 'draft',
            'requested_user_id' => $by->id,
            'requested_by' => $by->name,
        ] + $details);

        $request->lines()->createMany($workers->map(fn (Model $worker) => match (true) {
            $worker instanceof OutsourceRenewalWorker => ['outsource_renewal_worker_id' => $worker->id, 'worker_id' => $worker->worker_id],
            $worker instanceof PermitRenewalWorker => ['permit_renewal_worker_id' => $worker->id, 'worker_id' => $worker->worker_id],
            default => ['worker_id' => $worker->id],
        } + ['name' => $worker->name, 'passport_no' => $worker->passport_no, 'amount' => $amounts[$worker->id]] + ($lines[$worker->id] ?? []))->all());
        $request->logRequested($by);

        return $request;
    }

    /** Asked for, on the tracking log of each renewal: who it is for there, when its workers are in more than one. */
    private function logRequested(User $by): void
    {
        $this->loadMissing('lines.permitRenewalWorker.renewal.workers', 'lines.outsourceRenewalWorker.renewal.workers');
        $renewals = $this->renewals();
        $contractor = ($name = $this->contractorName()) ? " ({$name})" : '';

        foreach ($renewals as $renewal) {
            $here = $renewals->count() === 1 ? $this->lines : $this->lines->filter(fn (PaymentRequestWorker $line) => $line->renewal()->is($renewal));
            $this->logOn($renewal, "{$this->purposeLabel()}, {$this->amountLabel()}".($renewals->count() === 1
                ? $renewal->forWhom($here).$contractor
                : " for {$this->workers_count} workers of {$renewals->count()} renewals, {$here->count()} of them here".$contractor).'.', $by->name);
        }
    }

    /**
     * Ask for the money to pay CIDB for the green cards of the workers in $ids, of any renewals of one kind still going on
     * (IsPaidForInRenewal::waitingForGreenCard()). Finance transfer it to $by.
     *
     * @param  list<int|string>  $ids  renewal worker IDs
     * @return Collection<int, PaymentRequest>
     */
    public static function askForGreenCards(User $by, string $kind, array $ids): Collection
    {
        $worker = $kind === 'plks' ? PermitRenewalWorker::class : OutsourceRenewalWorker::class;

        return self::ask($by, $kind, 'green_card', array_fill_keys($ids, null), function (array $ids) use ($worker) {
            $worker::whereKey($ids)->lockForUpdate()->pluck('id');

            return $worker::waitingForGreenCard()->whereKey($ids)->with(self::GREEN_CARD_WITH[$worker])->orderBy('name')->orderBy('id')->get();
        });
    }

    /**
     * A contractor's Normal workers who can be on a PLKS FOMEMA request for $purpose: every one, as they need a checkup for
     * each renewal, but one on a request not paid yet.
     *
     * @return Builder<Worker>
     */
    public static function fomemaWorkers(string $purpose, int $contractorId): Builder
    {
        return Worker::query()->where('workers.type', 'normal')->where('workers.contractor_id', $contractorId)
            ->whereNotIn('workers.id', PaymentRequestWorker::query()->select('worker_id')->whereNotNull('worker_id')
                ->whereHas('paymentRequest', fn (Builder $request) => $request->where('kind', 'plks')->where('purpose', $purpose)->whereIn('status', self::OPEN_STAGES)));
    }

    /**
     * Ask for a FOMEMA payment for Normal workers of one contractor or several, before their PLKS renewals are opened. Each
     * contractor pays first (the user, 29 Dec 2026), in e-CLAB: the ref. no. of its payment says so, which SKIM can't check
     * until e-CLAB's API is there. A contractor's workers stay together on the requests, as they are asked for in that order.
     *
     * @param  list<array{contractor: Contractor, amounts: array<int|string, float|string|null>, eclab_payment_ref: string}>  $contractors  each contractor once, with worker ID => their amount
     * @return Collection<int, PaymentRequest>
     */
    public static function askForFomema(User $by, string $purpose, array $contractors): Collection
    {
        abort_unless(in_array($purpose, self::FOMEMA_PURPOSES, true), 400);
        $asked = collect($contractors)->keyBy(fn (array $one) => $one['contractor']->id);
        abort_unless($asked->count() === count($contractors)
            && $asked->every(fn (array $one) => $one['amounts'] !== [] && trim($one['eclab_payment_ref']) !== ''), 400);

        $amounts = [];
        $lines = [];
        foreach ($asked as $contractorId => $one) {
            $amounts += $one['amounts'];
            $lines += array_fill_keys(array_keys($one['amounts']), ['contractor_id' => $contractorId, 'eclab_payment_ref' => trim($one['eclab_payment_ref'])]);
        }
        abort_unless(count($amounts) === $asked->sum(fn (array $one) => count($one['amounts'])), 400);

        return self::ask($by, 'plks', $purpose, $amounts, function (array $ids) use ($purpose, $asked) {
            // In the order of their IDs, so that two people asking at once wait for each other, not on each other
            $workers = Worker::whereKey($ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $free = $asked->flatMap(fn (array $one) => self::fomemaWorkers($purpose, $one['contractor']->id)->whereKey(array_keys($one['amounts']))->pluck('id'))->flip();

            return collect($ids)->filter(fn (int $id) => isset($free[$id]))->map(fn (int $id) => $workers[$id])->values();
        }, lines: $lines);
    }

    /**
     * The PLKS requests for $purpose that workers are on, not rejected or cancelled, by worker ID, the latest of each: one
     * not paid yet, which keeps them off another, or one paid in the last PAID_MONTHS months, which only says so.
     *
     * @param  iterable<int, int>  $workerIds
     * @return Collection<int, PaymentRequest>
     */
    public static function latestFomemaFor(string $purpose, iterable $workerIds): Collection
    {
        return PaymentRequestWorker::query()->whereIn('worker_id', $workerIds)
            ->whereHas('paymentRequest', fn (Builder $request) => $request->where('kind', 'plks')->where('purpose', $purpose)
                ->where(fn (Builder $q) => $q->whereIn('status', self::OPEN_STAGES)
                    ->orWhere(fn (Builder $q) => $q->where('status', 'paid')->whereDate('paid_at', '>=', today()->subMonthsNoOverflow(self::PAID_MONTHS)->toDateString()))))
            ->with('paymentRequest')->orderBy('payment_request_id')->get()
            ->mapWithKeys(fn (PaymentRequestWorker $line) => [$line->worker_id => $line->paymentRequest]);
    }

    // ----- Where it stands -----

    public function purposeLabel(): string
    {
        return self::PURPOSES[$this->purpose]['label'] ?? $this->purpose;
    }

    /** "RM 49,320.00". */
    public function amountLabel(): string
    {
        return 'RM '.number_format((float) $this->total_amount, 2);
    }

    /** "RM 223.56 each + RM 3.00 fee", "RM 2,055.00 each", or "Each worker's own amount" when they differ. */
    public function amountDetail(): string
    {
        $each = $this->amount_per_worker !== null ? 'RM '.number_format((float) $this->amount_per_worker, 2).' each' : 'Each worker\'s own amount';

        return $each.((float) $this->fee > 0 ? ' + RM '.number_format((float) $this->fee, 2).' fee' : '');
    }

    /** In approval, by the step it waits at: "Pending Finance". For green cards, paid is "Receipt to come", then "Completed". */
    public function stageLabel(): string
    {
        $step = $this->isInApproval() ? $this->approvalRequest?->currentStep() : null;

        return $step?->waitingLabel() ?? match (true) {
            $this->isAdvance() && $this->status === 'approved' => 'Approved, to transfer',
            $this->isAdvance() && $this->status === 'paid' => $this->isReceiptToCome() ? self::RECEIPT_TO_COME : 'Completed',
            default => self::STAGES[$this->status]['label'] ?? ucfirst($this->status),
        };
    }

    public function stageColor(): string
    {
        return $this->isReceiptToCome() ? 'amber' : self::STAGES[$this->status]['color'] ?? 'zinc';
    }

    /** Returned for correction: to send again, or cancel. */
    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }

    public function isInApproval(): bool
    {
        return $this->status === 'in_approval';
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN_STAGES, true);
    }

    /** Rejected or cancelled: its workers can go on another request. */
    public function isDropped(): bool
    {
        return in_array($this->status, self::DROPPED_STAGES, true);
    }

    /** Approved and not paid: the Mark as paid list's members (StatusLists), or a Super Admin, mark it paid once they pay it. */
    public function canMarkPaid(User $user): bool
    {
        return $this->status === 'approved' && StatusLists::allows('payment.mark_paid', $user);
    }

    /** Whether it can still be sent, paid or cancelled: an outsource renewal's stops with it (paymentsGoOn()). */
    public function goesOn(): bool
    {
        return $this->renewal?->paymentsGoOn() ?? true;
    }

    /** Money for green cards transferred to who asked: the receipt, or some worker's proforma invoice, is still to come from them. */
    public function isReceiptToCome(): bool
    {
        return $this->isAdvance() && $this->status === 'paid'
            && ($this->files->isEmpty() || $this->lines->contains(fn (PaymentRequestWorker $line) => $line->proformaInvoice() === null));
    }

    /** Whether $user can add the proforma invoices and the receipts, or put them right: once the money is transferred. */
    public function canAddProof(User $user): bool
    {
        return $this->isAdvance() && $this->status === 'paid' && $user->canEdit(self::MODULE);
    }

    /**
     * What $by gives once CIDB is paid in CIMS: the $proformaInvoice of the workers in $ids, of any renewals on this
     * request, and CIDB's receipts. Those of them not processed yet are now, on $on (Processed GC/TP).
     *
     * @param  list<int>  $ids  renewal worker IDs
     * @param  list<UploadedFile>  $receipts
     */
    public function addProof(User $by, string $proformaInvoice, ?CarbonInterface $on, array $ids, array $receipts): void
    {
        abort_unless($this->canAddProof($by) && array_diff($ids, $this->renewalWorkerIds()) === [], 403);

        DB::transaction(function () use ($by, $proformaInvoice, $on, $ids, $receipts) {
            foreach ($ids === [] ? [] : $this->renewals() as $renewal) {
                $workers = $renewal->load('workers.paymentRequests')->workers->whereIn('id', $ids);
                $toProcess = $renewal->workersAtStep('gc_transferred')->whereIn('id', $ids);
                $processed = $workers->whereNotIn('id', $toProcess->pluck('id'));
                if ($processed->isNotEmpty()) {
                    $processed->each->update(['proforma_invoice' => $proformaInvoice]);
                    $this->logOn($renewal, "Proforma invoice {$proformaInvoice}".$renewal->forWhom($processed).'.', $by->name);
                }
                if ($toProcess->isNotEmpty()) {
                    $renewal->processGreenCards($by, $on, $proformaInvoice, false, $toProcess->pluck('id')->all());
                }
            }
            foreach ($receipts as $receipt) {
                PaymentRequestFile::store($this, $receipt, $by);
            }
        });
        $this->proofAdded();
    }

    /** An invoice or a receipt was added, here or on a renewal: once all are in, the notice to who asked is done with. */
    public function proofAdded(): void
    {
        if (! $this->unsetRelations()->isReceiptToCome()) {
            $this->closeNotices();
        }
    }

    /**
     * Paid on $on ($paymentRef: the FPX or bank ref., if any). A Lanjutan payment moves its workers on (PaysForWorkers); the
     * money for green cards is with who asked for it now, who is told.
     */
    public function markPaid(User $by, CarbonInterface $on, ?string $paymentRef): void
    {
        abort_unless($this->canMarkPaid($by) && $this->goesOn(), 403);
        $paymentRef = trim((string) $paymentRef) ?: null;

        DB::transaction(function () use ($by, $on, $paymentRef) {
            $this->update(['status' => 'paid', 'paid_at' => $on, 'paid_by' => $by->name, 'payment_ref' => $paymentRef]);
            $this->logEvent(($this->isAdvance() ? "Money transferred to {$this->requested_by}" : 'Paid').($paymentRef ? " (ref. {$paymentRef})" : '').'.', $by->name);
            if ($this->purpose === 'lanjutan') {
                $this->renewals()->each(fn (OutsourceRenewal|PermitRenewal $renewal) => $renewal->lanjutanPaid($this, $by, $on));
            }
            $this->closeNotices();
            if ($this->isAdvance() && $this->requester?->isNot($by)) {
                $this->requester->notify(new PaymentRequestNotice($this, "{$this->amountLabel()} transferred to you",
                    "{$this->summaryLine()} Pay CIDB in CIMS, then add the proforma invoice and the receipt to the request.", 'green'));
            }
        });
    }

    /** Still open, by staff who may change the module. */
    public function canCancel(User $user): bool
    {
        return $this->isOpen() && $user->canEdit(self::MODULE) && $this->goesOn();
    }

    /**
     * Cancelled before it is paid: its workers can go on another request. Its approval request not yet decided is
     * withdrawn. Checked under the lock, as an approver may decide it at the same time; an approved one can be cancelled too.
     */
    public function cancel(User $by, string $reason): void
    {
        $reason = trim($reason);

        ApprovalRequest::locking($this, function (self $request) use ($by, $reason): void {
            abort_unless($request->isOpen(), 400);
            ApprovalRequest::withdrawFor($request);
            $request->update(['status' => 'cancelled', 'cancelled_at' => today(), 'cancelled_by' => $by->name, 'cancel_reason' => $reason]);
            $request->logEvent("Cancelled: {$reason}", $by->name);
            $request->closeNotices();
        });
        $this->refresh();
    }

    // ----- Approval (GoesForApproval) -----

    /** Its kind of application goes by its purpose, PLKS or outsource: a FOMEMA checkup, an appeal, Lanjutan and green cards each have their steps. */
    public function approvalFlowType(): string
    {
        return "payment_{$this->purpose}";
    }

    /** Why one just asked for, or returned, can't be sent for approval, or null. */
    public function sendProblem(): ?string
    {
        return $this->lines()->doesntExist() ? 'The request has no workers.' : $this->limitProblem();
    }

    /**
     * Sent for approval by $by, when it is asked for, or again once returned. Checked under the lock, so it is sent once.
     *
     * @return ?string Why it wasn't sent, or null once it is.
     */
    public function sendForApproval(User $by): ?string
    {
        $why = ApprovalRequest::locking($this, function (self $request) use ($by): ?string {
            if (! $request->isDraft()) {
                return "{$request->approvalName()} is “{$request->stageLabel()}” now.";
            }
            if ($problem = $request->sendProblem()) {
                return $problem;
            }

            $request->update(['status' => 'in_approval']);
            $round = ApprovalRequest::send($request, $by)->round;
            $request->logEvent($round > 1 ? "Sent for approval again (round {$round})." : 'Sent for approval.', $by->name);
            $request->closeNotices();

            return null;
        });
        $this->refresh();

        return $why;
    }

    public function approvalCheck(): ?string
    {
        return $this->isInApproval() ? $this->limitProblem() : 'The payment request is no longer waiting for approval.';
    }

    private function limitProblem(): ?string
    {
        return (float) $this->total_amount > self::LIMIT ? 'One payment request is at most RM '.number_format(self::LIMIT).'.' : null;
    }

    /** Each decision is kept on its renewals' tracking logs. Whoever asked hears of it from the approval request itself. */
    public function stepDecided(ApprovalRequestStep $step): void
    {
        $this->logEvent($step->decisionLabel().($step->note ? ($step->outcome === 'approved' ? '. ' : ': ').$step->note : '.'), (string) $step->deciderLabel());
    }

    /** Those who mark it paid are told, the approver too if they are one of them: paying it is what they do next. */
    public function approvedByAll(User $by, ?string $note): void
    {
        $this->update(['status' => 'approved']);
        Notification::send(StatusLists::members('payment.mark_paid'), new PaymentRequestNotice($this, "{$this->approvalName()} approved, to pay",
            "{$this->summaryLine()} Next: ".lcfirst($this->howToPay()).', then mark it '.($this->isAdvance() ? 'transferred' : 'paid').'.', 'green'));
    }

    /** "Pay it by FPX on FWCMS", "Transfer it to Aida Kamaruddin": how Finance pay it once approved. */
    public function howToPay(): string
    {
        return match ($this->purpose) {
            'lanjutan' => 'Pay it by FPX on FWCMS',
            'green_card' => "Transfer it to {$this->requested_by}",
            default => 'Pay it',
        };
    }

    /** It ends like one cancelled, with nothing to undo: its workers can go on another request. */
    public function rejectedInApproval(User $by, string $note): void
    {
        $this->update(['status' => 'rejected']);
        $this->closeNotices();
    }

    public function onceRejected(): ?string
    {
        return ($this->renewal?->isOpen() ?? true) ? 'Its workers can go on another request, in Renewal > Payment Requests.' : null;
    }

    /** Nothing in it can be changed, so one no longer wanted is cancelled instead. */
    public function canBeTakenBack(): bool
    {
        return false;
    }

    /** One returned waits to be sent again, or cancelled. */
    public function backToDraft(): void
    {
        $this->update(['status' => 'draft']);
    }

    public function howToSendAgain(): string
    {
        return 'send it for approval again in Renewal > Payment Requests, or cancel it and ask again';
    }

    public function approvalName(): string
    {
        return "Payment request {$this->reference_no}";
    }

    /**
     * "Lanjutan, RM 49,320.00 for 24 workers (outsource renewal 100260/12/26).", "FOMEMA checkup, … for 2 workers of Mega
     * Bina Sdn. Bhd. (e-CLAB payment OR-L-123456-1234).", "… for 9 workers of 5 contractors (5 e-CLAB payments)."
     */
    public function summaryLine(): string
    {
        return "{$this->purposeLabel()}, {$this->amountLabel()} for {$this->workers_count} ".str('worker')->plural($this->workers_count)
            .(($contractor = $this->contractorName() ?? $this->contractorsLabel()) ? " of {$contractor}" : '')
            .(($for = $this->forLabel()) ? " ({$for})" : '').'.';
    }

    /** "3 contractors", for a PLKS FOMEMA request of more than one, else null. */
    public function contractorsLabel(): ?string
    {
        $count = $this->lines->pluck('contractor_id')->filter()->unique()->count();

        return $count > 1 ? "{$count} contractors" : null;
    }

    /** What it is for, in a sentence: "outsource renewal 100260/12/26", "PLKS renewals 100250/12/26 and 100251/12/26", "e-CLAB payment OR-L-123456-1234" or "5 e-CLAB payments" for a PLKS FOMEMA one. */
    public function forLabel(): string
    {
        $renewals = $this->renewals()->pluck('workorder_no');
        $kind = $this->isPlks() ? 'PLKS' : 'outsource';
        $payments = $this->eclabPaymentRefs();

        return match (true) {
            $payments->count() > 3 => "{$payments->count()} e-CLAB payments",
            $payments->isNotEmpty() => 'e-CLAB '.str('payment')->plural($payments->count()).' '.$payments->join(', ', ' and '),
            $renewals->isEmpty() => '',
            $renewals->count() > 3 => "{$renewals->count()} {$kind} renewals",
            default => "{$kind} ".str('renewal')->plural($renewals->count()).' '.$renewals->join(', ', ' and '),
        };
    }

    /** On the tracking log of each renewal its workers are in. */
    private function logEvent(string $remarks, string $by): void
    {
        $this->renewals()->each(fn (OutsourceRenewal|PermitRenewal $renewal) => $this->logOn($renewal, $remarks, $by));
    }

    private function logOn(OutsourceRenewal|PermitRenewal $renewal, string $remarks, string $by): void
    {
        $log = $renewal instanceof PermitRenewal ? PermitRenewalLog::class : OutsourceRenewalLog::class;
        $log::event($renewal, "Payment request {$this->reference_no}: {$remarks}", $by);
    }

    /** Once someone acts, the notices about what was waiting are done with. */
    private function closeNotices(): void
    {
        DatabaseNotification::query()->where('type', PaymentRequestNotice::class)->where('data->payment_request_id', $this->id)->whereNull('read_at')->update(['read_at' => now()]);
    }
}
