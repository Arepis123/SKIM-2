<?php

namespace App\Models;

use App\Models\Concerns\CoversFees;
use App\Support\AdvisedWork;
use App\Support\ReceiptFees;
use Carbon\CarbonInterface;
use Database\Factories\PaymentAdviceFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * A payment advice: what CLAB asks a contractor to pay, fee by fee (PaymentAdviceLine), before it does the work. Finance
 * issue it for anything (Finance > Payment Advices); Operation for PLKS renewals and VDR, in those modules (module), where
 * SKIM works out the fees and staff can't change them (AdvisedWork). That one is for an application (subject), or issued
 * before there is one, and then used for it once there is (HasPaymentAdvices). Once paid, a receipt is issued from it, which makes it Paid; if that receipt is
 * cancelled, it waits for payment again. One no longer wanted is withdrawn, not deleted: its number was used.
 */
class PaymentAdvice extends Model
{
    /** @use HasFactory<PaymentAdviceFactory> */
    use CoversFees, HasFactory;

    protected $table = 'payment_advices';

    protected $guarded = [];

    /** @var array<string, array{label: string, color: string}> worked out from its receipt and withdrawal, not kept */
    public const STATUSES = [
        'waiting' => ['label' => 'Awaiting payment', 'color' => 'amber'],
        'paid' => ['label' => 'Paid', 'color' => 'green'],
        'withdrawn' => ['label' => 'Withdrawn', 'color' => 'zinc'],
    ];

    /** The middle of an advice no., as legacy's (P/EXT/038154); any other payment type has its own code (Receipt::TYPES). */
    private const CODES = ['renewal_permit' => 'EXT', 'vdr_outsource' => 'VDR', 'vdr_case' => 'VDR', 'local_worker' => 'LOCAL'];

    /** Days an advice may wait before it is counted as late. */
    public const LATE_DAYS = 30;

    /** Where to pay, as on CLAB's own payment form (resources/files/borang-bayaran-atas-talian.pdf). */
    public const PAY_TO = [
        'name' => 'CONSTRUCTION LABOUR EXCHANGE CENTRE BERHAD', 'bank' => 'CIMB ISLAMIC BANK BERHAD',
        'account' => '8600055032', 'email' => 'fin_payment@clab.com.my',
    ];

    protected function casts(): array
    {
        return [
            'issued_on' => 'date', 'withdrawn_at' => 'datetime', 'workers_count' => 'integer', 'number' => 'integer',
            'amount' => 'decimal:2', 'sst' => 'decimal:2', 'sst_percent' => 'decimal:2', 'total' => 'decimal:2',
        ];
    }

    /** @return HasMany<PaymentAdviceLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(PaymentAdviceLine::class);
    }

    /** @return BelongsTo<Contractor, $this> who is to pay, if a contractor (or CLAB itself) */
    public function contractor(): BelongsTo
    {
        return $this->belongsTo(Contractor::class)->withoutGlobalScope(Contractor::NOT_CLAB);
    }

    /** @return HasOne<Receipt, $this> the receipt it was paid with; one since cancelled doesn't count */
    public function receipt(): HasOne
    {
        return $this->hasOne(Receipt::class)->whereNull('receipts.cancelled_at');
    }

    /** @return MorphTo<Model, $this> the PLKS renewal or VDR batch it is for, once there is one */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    /** @return BelongsToMany<Worker, $this> the workers to renew, for one issued in Renewal */
    public function workers(): BelongsToMany
    {
        return $this->belongsToMany(Worker::class, 'payment_advice_worker');
    }

    /** By status, a STATUSES key; anything else leaves them all. */
    public function scopeWithStatus(Builder $query, string $status): void
    {
        match ($status) {
            'waiting' => $query->whereNull('payment_advices.withdrawn_at')->whereDoesntHave('receipt'),
            'paid' => $query->whereNull('payment_advices.withdrawn_at')->whereHas('receipt'),
            'withdrawn' => $query->whereNotNull('payment_advices.withdrawn_at'),
            default => null,
        };
    }

    /** Dated in these days, both included; either may be open (as Receipt's receivedBetween). */
    public function scopeIssuedBetween(Builder $query, ?CarbonInterface $from, ?CarbonInterface $to = null): void
    {
        $query->when($from, fn (Builder $q) => $q->where('payment_advices.issued_on', '>=', $from->toDateString()))
            ->when($to, fn (Builder $q) => $q->where('payment_advices.issued_on', '<', $to->copy()->addDay()->toDateString()));
    }

    // ----- Issuing, changing and withdrawing -----

    /**
     * Issues an advice, with the next number.
     *
     * @param  array<string, mixed>  $details  its columns, without its number and totals
     * @param  array<string, array{amount: string, sst: string, description: ?string}>  $lines  by fee
     * @param  list<int>  $workerIds  the workers it is for, if they are in Labour
     */
    public static function issue(array $details, array $lines, User $by, array $workerIds = [], PermitRenewal|VdrBatch|null $subject = null): self
    {
        // One at a time, as receipts are (Receipt::issue)
        return Cache::lock('payment-advice-number', 10)->block(10, fn (): self => DB::transaction(function () use ($details, $lines, $by, $workerIds, $subject): self {
            abort_if((bool) $subject?->refresh()->currentAdvice(), 409, 'It has a payment advice already.');

            $number = self::nextNumber();
            $advice = self::create([
                'number' => $number, 'advice_no' => self::adviceNo($details['payment_type'], $number),
                'sst_percent' => ReceiptFees::current()->rate('sst_percent'), 'created_by_id' => $by->id, 'created_by_name' => $by->name,
                'subject_type' => $subject?->getMorphClass(), 'subject_id' => $subject?->id,
            ] + self::totals($lines) + $details);
            $advice->saveLines($lines);
            $advice->workers()->attach($workerIds);
            $advice->tellSubject("Payment advice {$advice->advice_no} issued: RM ".number_format((float) $advice->total, 2).'.', $by);

            return $advice;
        }, 3));
    }

    /** Issued before there was an application: used for this one from now, with its receipt no. if it is paid already. */
    public function useFor(PermitRenewal|VdrBatch $subject, User $by): void
    {
        DB::transaction(function () use ($subject, $by): void {
            $advice = self::lockForUpdate()->findOrFail($this->id);
            abort_unless($advice->subject_id === null && $advice->withdrawn_at === null && ! $subject->refresh()->currentAdvice(), 409, 'That payment advice can\'t be used here any more.');

            $this->subject()->associate($subject)->save();
            $this->tellSubject("Payment advice {$this->advice_no}, issued before the application, is used for it.", $by);
            if ($advice->receipt) {
                $subject->fillInReceipt($advice->receipt, $this->advice_no, $by);
            }
        });
    }

    /** In the tracking log of the application it is for, if any. */
    private function tellSubject(string $text, User $by): void
    {
        $this->subject?->logPaymentAdvice($text, $by->name);
    }

    /** "P/EXT/038155". */
    public static function adviceNo(string $paymentType, int $number): string
    {
        return sprintf('P/%s/%06d', self::CODES[$paymentType] ?? Receipt::TYPES[$paymentType]['code'], $number);
    }

    /**
     * Corrects one still waiting for payment: it keeps its number, and so its payment type.
     *
     * @param  array<string, mixed>  $details
     * @param  array<string, array{amount: string, sst: string, description: ?string}>  $lines
     */
    public function correct(array $details, array $lines): void
    {
        DB::transaction(function () use ($details, $lines): void {
            abort_unless(self::lockForUpdate()->findOrFail($this->id)->isWaiting(), 403, 'Only a payment advice still waiting for payment can be changed.');

            $this->saveCorrection(self::totals($lines) + collect($details)->except('payment_type')->all(), $lines);
        });
    }

    /** Who it is for the attention of, their phone and the remarks: all that Operation change on one still waiting for payment. */
    public function correctContact(?string $attention, ?string $phone, ?string $remarks): void
    {
        DB::transaction(function () use ($attention, $phone, $remarks): void {
            abort_unless(self::lockForUpdate()->findOrFail($this->id)->isWaiting(), 403, 'Only a payment advice still waiting for payment can be changed.');

            $this->update(['attention' => $attention, 'phone' => $phone, 'remarks' => $remarks]);
        });
    }

    /** No longer to be paid. False when it has been paid or withdrawn since. */
    public function withdraw(string $reason, User $by): bool
    {
        return DB::transaction(function () use ($reason, $by): bool {
            if (! self::lockForUpdate()->findOrFail($this->id)->isWaiting()) {
                return false;
            }

            $this->update(['withdrawn_at' => now(), 'withdrawn_by' => $by->name, 'withdraw_reason' => $reason]);
            $this->tellSubject("Payment advice {$this->advice_no} withdrawn. Reason: {$reason}", $by);

            return true;
        });
    }

    // ----- In Renewal and VDR -----

    /** Whether $user sees and prints it: in Finance, or in the module its payment type belongs to. */
    public function canBeSeenBy(User $user): bool
    {
        $module = array_find_key(AdvisedWork::PAYMENT_TYPES, fn (array $types): bool => in_array($this->payment_type, $types, true));

        return $user->canOpen('finance') || ($module && $user->canOpen($module));
    }

    /**
     * Whether $user corrects or withdraws it in the module it was issued in: while it waits for payment, and its
     * application isn't locked. One issued in Finance is Finance's to change.
     */
    public function canBeChangedInModuleBy(User $user): bool
    {
        return $this->module !== 'finance' && $user->canEdit($this->module) && $this->isWaiting() && ! $this->subject?->isDone();
    }

    // ----- Shown -----

    /** A STATUSES key. */
    public function status(): string
    {
        return match (true) {
            $this->withdrawn_at !== null => 'withdrawn',
            $this->receipt !== null => 'paid',
            default => 'waiting',
        };
    }

    public function isWaiting(): bool
    {
        return $this->status() === 'waiting';
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status()]['label'];
    }

    /** The application it is for: "PLKS renewal 100250/12/26", "VDR batch 569". */
    public function subjectLabel(): ?string
    {
        return $this->subject instanceof VdrBatch ? "VDR batch {$this->subject->batch_no}" : $this->subject?->approvalName();
    }

    /** That application's page, on the tab with its payment advice. */
    public function subjectUrl(): ?string
    {
        return $this->subject ? route($this->subject instanceof VdrBatch ? 'vdr.batches.show' : 'renewals.show', [$this->subject, 'tab' => 'documents']) : null;
    }

    public function statusColor(): string
    {
        return self::STATUSES[$this->status()]['color'];
    }

    /**
     * Printed: a row a fee, under whose it is, CLAB's own first. Before CLAB's service tax, which has its own row below, but
     * with an insurer's SST in it, as on the receipt. A unit price is given where the workers divide the fee to the sen;
     * an insurance premium is for them all together.
     *
     * @return list<array{for: string, fees: list<array{label: string, premium: bool, unit: ?string, total: string}>}>
     */
    public function printedRows(): array
    {
        return collect($this->linesByPayee())->flatMap(fn (array $group): array => $group['lines'])
            ->groupBy(fn (PaymentAdviceLine $line): string => ReceiptFees::collectedFor($line->fee))
            ->sortBy(fn ($lines, string $for): int => $for === 'CLAB' ? 0 : 1)
            ->map(fn ($lines, string $for): array => ['for' => $for, 'fees' => $lines->map(function (PaymentAdviceLine $line): array {
                $total = ReceiptFees::sen(self::totals([$line->fee => $line->only(['amount', 'sst'])])['amount']);
                $isPremium = ! ReceiptFees::sstIsClabs($line->fee);

                return [
                    'label' => $line->printed(),
                    'premium' => $isPremium,
                    'unit' => $isPremium ? null : $this->unitPrice($total),
                    'total' => ReceiptFees::rm($total),
                ];
            })->values()->all()])
            ->values()->all();
    }
}
