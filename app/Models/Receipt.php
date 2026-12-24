<?php

namespace App\Models;

use App\Models\Concerns\CoversFees;
use App\Support\ReceiptFees;
use Carbon\CarbonInterface;
use Database\Factories\ReceiptFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * An official receipt: money CLAB received, usually from a contractor, and the fees it covers (ReceiptLine, one a fee).
 * Finance issue it (Finance > Receipts), from the payment advice it was paid on if there is one. Its number runs on through every region and is never used again, so one issued
 * by mistake is cancelled, not deleted. Operation key its number in on a PLKS renewal or a VDR batch (usedOn).
 */
class Receipt extends Model
{
    /** @use HasFactory<ReceiptFactory> */
    use CoversFees, HasFactory;

    protected $guarded = [];

    /** CLAB's offices, as at the end of a receipt no.; every receipt since 2024 is Kuala Lumpur's. */
    public const REGIONS = ['KL' => 'Kuala Lumpur', 'JB' => 'Johor', 'PP' => 'Pulau Pinang'];

    /**
     * What every VDR receipt has, whatever the workers' country. In legacy (Mar 2024 to Dec 2026) those for workers from
     * Bangladesh, who come under the special quota, also had the levy, its fees and a salary deposit; the others had the
     * transportation fee instead, and no levy.
     */
    private const VDR_FEES = ['clab_transit_centre', 'clab_green_card', 'jim_plks', 'jim_fees', 'jim_visa', 'fomema_medical', 'insurance_ig', 'insurance_fwhs', 'fomema_processing'];

    /**
     * What a receipt is for, in the order of legacy's list. fees: the ones a new receipt of this type starts with, those
     * nearly every legacy receipt of the type had (staff take away and add others). code: legacy's, in the printed
     * receipt's note. workers, country: needed for it. by_country: the fees for workers from there instead (usualFees).
     *
     * @var array<string, array{label: string, code: string, fees: list<string>, by_country?: array<string, list<string>>, workers?: bool, country?: bool}>
     */
    public const TYPES = [
        'vdr' => ['label' => 'VDR', 'code' => 'V', 'workers' => true, 'country' => true, 'fees' => [...self::VDR_FEES, 'transportation'],
            'by_country' => ['Bangladesh' => [...self::VDR_FEES, 'jim_levy', 'quota_admin', 'quota_documentation', 'salary_deposit']]],
        'renewal_permit' => ['label' => 'Renewal Permit', 'code' => 'R', 'workers' => true, 'country' => true, 'fees' => ['renewal_admin', 'renewal_green_card', 'jim_plks', 'jim_fees', 'jim_visa', 'jim_levy', 'insurance_ig', 'insurance_fwhs']],
        'contractor_registration' => ['label' => 'Contractor Registration', 'code' => 'CR', 'fees' => []],
        'contractor_renewal' => ['label' => 'Contractor Renewal', 'code' => 'CRN', 'fees' => []],
        'rehiring' => ['label' => 'Rehiring', 'code' => 'REH', 'workers' => true, 'fees' => []],
        'local_transfer' => ['label' => 'Local Transfer', 'code' => 'LT', 'workers' => true, 'fees' => ['clab_admin', 'clab_transit_centre', 'transportation']],
        'g1g3' => ['label' => 'G1-G3 Programme', 'code' => 'G13', 'workers' => true, 'country' => true, 'fees' => ['jim_plks', 'jim_fees', 'jim_visa']],
        'local_worker' => ['label' => 'Local Worker', 'code' => 'LW', 'workers' => true, 'fees' => []],
        'green_card' => ['label' => 'Green Card', 'code' => 'GRC', 'workers' => true, 'fees' => ['green_card_processing', 'green_card_replacement']],
        'clab_fee' => ['label' => 'CLAB Fee', 'code' => 'FEE', 'fees' => []],
        'transit_centre' => ['label' => 'Transit Centre', 'code' => 'T', 'workers' => true, 'fees' => ['transit_fees']],
        'cancel_permit' => ['label' => 'Cancel Permit', 'code' => 'CP', 'workers' => true, 'country' => true, 'fees' => ['jim_cancel_permit']],
        'compound' => ['label' => 'Compound', 'code' => 'COM', 'workers' => true, 'fees' => ['jim_compound']],
        'special_pass' => ['label' => 'Special Pass', 'code' => 'SP', 'workers' => true, 'fees' => ['jim_special_pass']],
        'fomema' => ['label' => 'Fomema', 'code' => 'F', 'workers' => true, 'fees' => ['fomema_medical', 'fomema_processing']],
        'sicw' => ['label' => 'SICW', 'code' => 'SICW', 'workers' => true, 'fees' => ['sicw_admin', 'sicw_class', 'sicw_green_card']],
        'sicw_renewal' => ['label' => 'SICW Renewal', 'code' => 'SICW-R', 'workers' => true, 'fees' => ['sicw_renewal_admin', 'sicw_green_card']],
        'others' => ['label' => 'Others', 'code' => 'O', 'fees' => []],
    ];

    /** How it was paid. ref: a reference is needed, saying which cheque, or how much each way; it is printed in the method's place. */
    public const METHODS = [
        'online_transfer' => ['label' => 'Online transfer'],
        'credit_card' => ['label' => 'Credit card'],
        'debit_card' => ['label' => 'Debit card'],
        'cheque' => ['label' => 'Cheque or bank draft', 'ref' => 'Cheque / bank draft no.'],
        'cdm' => ['label' => 'Cash deposit (CDM)'],
        'mixed' => ['label' => 'More than one way', 'ref' => 'How it was paid'],
    ];

    /** The list's status filter. */
    public const STATUSES = ['issued' => 'Issued', 'cancelled' => 'Cancelled'];

    /** Days between two receipts for the same payer, type and total that make the second look like the first issued twice. */
    public const DUPLICATE_DAYS = 7;

    protected function casts(): array
    {
        return [
            'received_on' => 'date', 'paid_on' => 'date', 'cancelled_at' => 'datetime', 'workers_count' => 'integer', 'number' => 'integer',
            'amount' => 'decimal:2', 'sst' => 'decimal:2', 'sst_percent' => 'decimal:2', 'discount' => 'decimal:2', 'total' => 'decimal:2',
        ];
    }

    /** @return HasMany<ReceiptLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(ReceiptLine::class);
    }

    /** @return BelongsTo<Contractor, $this> who paid, if a contractor (or CLAB itself) */
    public function contractor(): BelongsTo
    {
        return $this->belongsTo(Contractor::class)->withoutGlobalScope(Contractor::NOT_CLAB);
    }

    /** @return BelongsTo<PaymentAdvice, $this> the payment advice it was paid on, if one was issued */
    public function paymentAdvice(): BelongsTo
    {
        return $this->belongsTo(PaymentAdvice::class);
    }

    /** Receipts that count: not cancelled. */
    public function scopeIssued(Builder $query): void
    {
        $query->whereNull('receipts.cancelled_at');
    }

    /** Dated in these days, both included; either may be open. Up to the day after, as the test database keeps a time with each date. */
    public function scopeReceivedBetween(Builder $query, ?CarbonInterface $from, ?CarbonInterface $to = null): void
    {
        $query->when($from, fn (Builder $q) => $q->where('receipts.received_on', '>=', $from->toDateString()))
            ->when($to, fn (Builder $q) => $q->where('receipts.received_on', '<', $to->copy()->addDay()->toDateString()));
    }

    /** @return list<string> the fees a payment type (a TYPES key) usually has, for workers from this country */
    public static function usualFees(string $paymentType, ?string $country = null): array
    {
        $about = self::TYPES[$paymentType] ?? [];

        return $about['by_country'][$country] ?? $about['fees'] ?? [];
    }

    // ----- Issuing, changing and cancelling -----

    /**
     * Issues a receipt, with the next number. payment_advice_id: the advice it was paid on, which must still be waiting
     * for payment.
     *
     * @param  array<string, mixed>  $details  its columns, without its number and totals
     * @param  array<string, array{amount: string, sst: string, description: ?string}>  $lines  by fee
     */
    public static function issue(array $details, array $lines, User $by): self
    {
        // One at a time, so receipts issued at the same moment wait for their number rather than fail
        return Cache::lock('receipt-number', 10)->block(10, fn (): self => DB::transaction(function () use ($details, $lines, $by): self {
            $advice = ($details['payment_advice_id'] ?? null) ? PaymentAdvice::lockForUpdate()->findOrFail($details['payment_advice_id']) : null;
            if ($advice && ! $advice->isWaiting()) {
                throw ValidationException::withMessages(['adviceId' => $advice->receipt
                    ? "Payment advice {$advice->advice_no} already has a receipt, {$advice->receipt->receipt_no}."
                    : "Payment advice {$advice->advice_no} was withdrawn."]);
            }

            $number = self::nextNumber();
            $receipt = self::create([
                'number' => $number, 'receipt_no' => sprintf('OR%06d-%s', $number, $details['region']),
                'sst_percent' => ReceiptFees::current()->rate('sst_percent'), 'created_by_id' => $by->id, 'created_by_name' => $by->name,
            ] + self::totals($lines, $details['discount'] ?? 0) + $details);
            $receipt->saveLines($lines);

            return $receipt;
        }, 3));
    }

    /**
     * Corrects a receipt: it keeps its number, region and payment advice.
     *
     * @param  array<string, mixed>  $details
     * @param  array<string, array{amount: string, sst: string, description: ?string}>  $lines
     */
    public function correct(array $details, array $lines): void
    {
        DB::transaction(function () use ($details, $lines): void {
            abort_if(self::lockForUpdate()->findOrFail($this->id)->isCancelled(), 403, 'A cancelled receipt can\'t be changed.');

            $this->saveCorrection(self::totals($lines, $details['discount'] ?? 0) + collect($details)->except(['region', 'payment_advice_id'])->all(), $lines);
        });
    }

    /** Cancelled for good: it keeps its number and shows as cancelled. False when someone already has. */
    public function cancel(string $reason, User $by): bool
    {
        return DB::transaction(function () use ($reason, $by): bool {
            if (self::lockForUpdate()->findOrFail($this->id)->isCancelled()) {
                return false;
            }

            return $this->update(['cancelled_at' => now(), 'cancelled_by' => $by->name, 'cancel_reason' => $reason]);
        });
    }

    /**
     * Receipts this one looks like issued a second time, as most of legacy's cancelled receipts were: from the same
     * payer, for the same type and total within DUPLICATE_DAYS, or for a payment with the same reference.
     *
     * @param  array{contractor_id: ?int, received_from: string, payment_type: string, received_on: string, payment_ref: ?string, total: string}  $details
     * @return Collection<int, self>
     */
    public static function lookingLike(array $details, ?int $exceptId = null): Collection
    {
        $on = Carbon::parse($details['received_on']);

        return self::issued()
            ->when($exceptId, fn (Builder $query) => $query->whereKeyNot($exceptId))
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $same) => $same
                    ->when($details['contractor_id'], fn (Builder $q, int $id) => $q->where('contractor_id', $id), fn (Builder $q) => $q->where('received_from', $details['received_from']))
                    ->where('payment_type', $details['payment_type'])
                    ->where('total', $details['total'])
                    ->receivedBetween($on->copy()->subDays(self::DUPLICATE_DAYS), $on->copy()->addDays(self::DUPLICATE_DAYS)))
                ->when($details['payment_ref'], fn (Builder $q, string $ref) => $q->orWhere('payment_ref', $ref)))
            ->orderByDesc('received_on')->orderByDesc('number')->limit(5)->get();
    }

    // ----- Shown -----

    public function isCancelled(): bool
    {
        return $this->cancelled_at !== null;
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->isCancelled() ? 'cancelled' : 'issued'];
    }

    public function statusColor(): string
    {
        return $this->isCancelled() ? 'red' : 'green';
    }

    public function methodLabel(): string
    {
        return self::METHODS[$this->paid_by]['label'] ?? $this->paid_by;
    }

    // ----- Printed, as legacy's Official Receipt / Invoice -----

    /** Its number as printed, without "OR": "110803-KL". */
    public function printedNo(): string
    {
        return Str::after($this->receipt_no, 'OR');
    }

    /** "R - 3": legacy's code for the payment type, and how many workers. */
    public function printedNote(): string
    {
        return implode(' - ', array_filter([self::TYPES[$this->payment_type]['code'] ?? $this->typeLabel(), $this->workers_count]));
    }

    /**
     * A row for each payee with fees, and always the two Others: before CLAB's service tax, which has its own rows below,
     * but with an insurer's SST in it. A unit price is given where the workers divide the total to the sen.
     *
     * @return list<array{payee: string, paid: ?string, fees: string, workers: ?int, unit: ?string, total: string}>
     */
    public function printedRows(): array
    {
        $payees = collect(ReceiptFees::PAYEES)->map(fn (string $label, string $key) => $this->lines->filter(fn (ReceiptLine $line): bool => $line->payee() === $label));
        $order = array_flip(array_keys(ReceiptFees::all()));

        return $payees->filter(fn ($lines, string $key): bool => $lines->isNotEmpty() || in_array($key, ['others_sst', 'others'], true))
            ->map(function ($lines, string $key) use ($order): array {
                $total = ReceiptFees::sen(self::totals($lines->keyBy('fee')->map->only(['amount', 'sst'])->all(), 0)['amount']);
                $paid = $lines->isNotEmpty();

                return [
                    'payee' => mb_strtoupper(ReceiptFees::PAYEES[$key]),
                    'paid' => $paid ? mb_strtoupper((isset(self::METHODS[$this->paid_by]['ref']) ? $this->payment_ref : null) ?? $this->methodLabel()) : null,
                    'fees' => $lines->sortBy(fn (ReceiptLine $line): int => $order[$line->fee] ?? PHP_INT_MAX)
                        ->map(fn (ReceiptLine $line): string => $line->printed())->implode(', '),
                    'workers' => $paid ? $this->workers_count : null,
                    'unit' => $paid && $key !== 'insurance' ? $this->unitPrice($total) : null,
                    'total' => ReceiptFees::rm($total),
                ];
            })->values()->all();
    }

    /**
     * The PLKS renewals and VDR batches Operation keyed this receipt's number in on, each with its page for those who
     * open its module.
     *
     * @return list<array{label: string, url: ?string}>
     */
    public function usedOn(User $user): array
    {
        return [
            ...PermitRenewal::where('receipt_no', $this->receipt_no)->orderBy('id')->get(['id', 'workorder_no'])
                ->map(fn (PermitRenewal $renewal): array => ['label' => "PLKS renewal {$renewal->workorder_no}", 'url' => $user->canOpen('renewal') ? route('renewals.show', $renewal) : null]),
            ...VdrBatch::where('receipt_no', $this->receipt_no)->orderBy('id')->get(['id', 'batch_no'])
                ->map(fn (VdrBatch $batch): array => ['label' => "VDR batch {$batch->batch_no}", 'url' => $user->canOpen('vdr') ? route('vdr.batches.show', $batch) : null]),
        ];
    }
}
