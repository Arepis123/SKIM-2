<?php

namespace App\Models;

use App\Models\Concerns\HasPaymentRequests;
use App\Support\OutsourceContract;
use App\Support\VdrBiodata;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A worker applied for in a VDR batch: their biodata (VdrBiodata::LABELS), then their FWCMS reference, entry date,
 * Calling Visa (receipt, when it was printed, expiry and the date its fee was paid) and whether they turned up (PTM: Pekerja Tidak Masuk, one who will not come).
 * Their eVisa (submitted, then printed) and work permit have dates of their own too: each is recorded worker by worker,
 * and the VDR dashboard counts them (VdrProgress). So are their arrival (entry_date) or not turning up (ptm_at), their
 * handover and, outsourced, the contract made before it: the workers of a batch come on different dates.
 * After the handover, their first work permit (PLKS), which legacy called First Year Renewal: their papers go to
 * Immigration (jim_submitted_at) and come back with it (plks_printed_at); then their CIDB green card is processed, on a
 * proforma invoice several of them may share, and received. One who leaves before either comes gets none
 * (NONE_TO_COME): no_plks_at or no_green_card_at says since when, its reason why.
 * CLAB pays for them on payment requests (PAID_FOR_AT; the user, 30 Dec 2026): FOMEMA, which nothing waits for; the PLKS,
 * to Immigration (plks_paid_at), before it can be recorded; and the green card, with the money transferred to the staff
 * who ask for it, unless the employer pays CIDB (green_card_by_employer).
 * Where each stands follows from these dates (stage()).
 * Each one uses one place in the workorder's quota, PTM included, unless the batch was rejected in approval and its places
 * given back. Their details can change while the batch is a draft. At handover, each one who came becomes a worker in Labour
 * (labourWorker). Someone who will not come, or came and has left since, can be applied for again (passportProblem()).
 */
class VdrBatchWorker extends Model
{
    use HasPaymentRequests;

    protected $guarded = [];

    /** Where a worker can stand from FWCMS until their green card, in order: stages of the batch too (VdrBatch::STAGES). */
    public const STAGES = ['submitted', 'visa_approved', 'arrived', 'handed_over', 'jim_submitted', 'jim_received'];

    /** What CLAB pays for them on a payment request, by purpose (PaymentRequest::PURPOSES), and the stages it can be asked for at. */
    private const PAID_FOR_AT = [
        'fomema' => ['arrived', 'handed_over', 'jim_submitted'],
        'fomema_appeal' => ['arrived', 'handed_over', 'jim_submitted'],
        'lanjutan' => ['jim_submitted'],
        'green_card' => ['jim_received'],
    ];

    /** Where a worker nobody asked FOMEMA for is pointed out: once submitted to JIM it was most likely done. */
    public const FOMEMA_DUE_AT = ['arrived', 'handed_over'];

    /** What may never come for a worker who leaves after the handover: its name, its columns and the stages it is waited for at. */
    public const NONE_TO_COME = [
        'plks' => ['name' => 'PLKS', 'at' => 'no_plks_at', 'reason' => 'no_plks_reason', 'stages' => ['handed_over', 'jim_submitted']],
        'green_card' => ['name' => 'green card', 'at' => 'no_green_card_at', 'reason' => 'no_green_card_reason', 'stages' => ['jim_received']],
    ];

    protected function casts(): array
    {
        return [
            'entry_date' => 'date', 'cv_expires_at' => 'date', 'cv_fee_paid_at' => 'date', 'is_ptm' => 'boolean', 'ptm_at' => 'date',
            'cv_printed_at' => 'date', 'evisa_submitted_at' => 'date', 'evisa_printed_at' => 'date', 'plks_printed_at' => 'date', 'no_plks_at' => 'date',
            'handed_over_at' => 'date', 'contract_starts_at' => 'date', 'contract_generated_at' => 'datetime',
            'passport_expires_at' => 'date', 'date_of_birth' => 'date', 'salary' => 'decimal:2',
            'jim_submitted_at' => 'date', 'plks_paid_at' => 'date', 'green_card_by_employer' => 'boolean', 'green_card_processed_at' => 'date', 'green_card_received_at' => 'date', 'no_green_card_at' => 'date',
        ];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(VdrBatch::class, 'vdr_batch_id');
    }

    public function recruiter(): BelongsTo
    {
        return $this->belongsTo(Recruiter::class);
    }

    /** The worker in Labour they became at handover. */
    public function labourWorker(): BelongsTo
    {
        return $this->belongsTo(Worker::class, 'worker_id');
    }

    /** The contractor they are brought in for. */
    public function currentContractor(): ?Contractor
    {
        return $this->batch->workorder->contractor;
    }

    public function contractorName(): string
    {
        return $this->currentContractor()?->name ?? '—';
    }

    // ----- Whose passport no. it is -----

    /**
     * Who has $passportNo already, so $worker, or a new one, can't: a worker of a VDR batch who is here or may still come,
     * or a worker in Labour who has not left. Null if nobody does.
     *
     * @param  bool  $held  read as it is saved, and kept from others until it is: two staff can't both be told it is free
     */
    public static function passportProblem(string $passportNo, ?self $worker = null, bool $held = false): ?string
    {
        $other = self::with('batch', 'labourWorker')->where('passport_no', $passportNo)
            ->when($worker, fn (Builder $q) => $q->whereKeyNot($worker->id))
            ->when($held, fn (Builder $q) => $q->lockForUpdate())
            ->get()->first(fn (self $other): bool => ! $other->canBeAppliedForAgain());
        if ($other) {
            return "{$other->name} has this passport no. already, in batch {$other->batch->batch_no}.";
        }

        $inLabour = Worker::notLeft([$passportNo])->first();

        return $inLabour ? "{$inLabour['name']} has this passport no. in Labour, still {$inLabour['still']}." : null;
    }

    /**
     * Whether they came and are no longer active in Labour, or will not come: they did not turn up, or their batch was
     * closed, refused by FWCMS, or rejected in approval with its quota places given back.
     */
    private function canBeAppliedForAgain(): bool
    {
        return match (true) {
            $this->handed_over_at !== null => $this->labourWorker?->status !== 'active',
            $this->is_ptm, $this->batch->places_released_at !== null => true,
            default => in_array($this->batch->status, ['closed', 'rejected'], true),
        };
    }

    // ----- Where they stand, once the batch is with FWCMS -----

    /** The day they had a visa to come with: their Calling Visa or their eVisa was printed, whichever was first. */
    public function visaPrintedAt(): ?CarbonInterface
    {
        return collect([$this->cv_printed_at, $this->evisa_printed_at])->filter()->min();
    }

    /** "CV 26CV0000001", or "eVisa" for one who came on it. */
    public function visaLabel(): string
    {
        return match (true) {
            $this->cv_receipt_no !== null => "CV {$this->cv_receipt_no}",
            $this->evisa_printed_at !== null => 'eVisa',
            default => '—',
        };
    }

    /**
     * The stage they wait at (STAGES), by their own dates: for a visa, to arrive, for their handover, to be submitted to
     * JIM, for their PLKS or for their green card. Null once nothing is left to wait for: their green card is received,
     * no PLKS or green card will come, or they did not turn up.
     */
    public function stage(): ?string
    {
        return match (true) {
            $this->is_ptm, $this->green_card_received_at !== null, $this->no_plks_at !== null, $this->no_green_card_at !== null => null,
            // Their record in Labour, which the PLKS goes on, was deleted
            $this->handed_over_at !== null && $this->worker_id === null => null,
            $this->plks_printed_at !== null => 'jim_received',
            $this->jim_submitted_at !== null => 'jim_submitted',
            $this->handed_over_at !== null => 'handed_over',
            $this->entry_date !== null => 'arrived',
            $this->visaPrintedAt() !== null => 'visa_approved',
            default => 'submitted',
        };
    }

    /** Neither done, with their green card, nor out of it: did not turn up (PTM), or no PLKS or green card will come. */
    public function scopeStillWaitedFor(Builder $query): Builder
    {
        return $query->where('vdr_batch_workers.is_ptm', false)
            ->whereNull(['vdr_batch_workers.green_card_received_at', 'vdr_batch_workers.no_plks_at', 'vdr_batch_workers.no_green_card_at']);
    }

    /** Workers waiting at $stage (STAGES), as stage() tells. */
    public function scopeAtStage(Builder $query, string $stage): Builder
    {
        $query->stillWaitedFor();
        if (in_array($stage, ['handed_over', 'jim_submitted', 'jim_received'], true)) {
            $query->whereNotNull('vdr_batch_workers.handed_over_at')->whereNotNull('vdr_batch_workers.worker_id');

            return match ($stage) {
                'jim_received' => $query->whereNotNull('vdr_batch_workers.plks_printed_at'),
                'jim_submitted' => $query->whereNull('vdr_batch_workers.plks_printed_at')->whereNotNull('vdr_batch_workers.jim_submitted_at'),
                'handed_over' => $query->whereNull(['vdr_batch_workers.plks_printed_at', 'vdr_batch_workers.jim_submitted_at']),
            };
        }
        $query->whereNull('vdr_batch_workers.handed_over_at');
        if ($stage === 'arrived') {
            return $query->whereNotNull('vdr_batch_workers.entry_date');
        }
        $query->whereNull('vdr_batch_workers.entry_date');

        return $stage === 'visa_approved'
            ? $query->where(fn (Builder $visa) => $visa->whereNotNull('vdr_batch_workers.cv_printed_at')->orWhereNotNull('vdr_batch_workers.evisa_printed_at'))
            : $query->whereNull(['vdr_batch_workers.cv_printed_at', 'vdr_batch_workers.evisa_printed_at']);
    }

    /**
     * How they stand in $batch, for its lists, or null before FWCMS and for one its ending left behind.
     *
     * @return array{label: string, color: string}|null
     */
    public function standing(VdrBatch $batch): ?array
    {
        return match (true) {
            $this->is_ptm => ['label' => 'PTM', 'color' => 'red'],
            $this->green_card_received_at !== null => ['label' => 'Green card received', 'color' => 'green'],
            $this->no_green_card_at !== null => ['label' => 'No green card', 'color' => 'zinc'],
            $this->no_plks_at !== null => ['label' => 'No PLKS', 'color' => 'zinc'],
            $this->plks_printed_at !== null => ['label' => 'Received from JIM', 'color' => 'cyan'],
            $this->jim_submitted_at !== null => ['label' => 'Submitted to JIM', 'color' => 'purple'],
            $this->handed_over_at !== null => ['label' => 'Handed over', 'color' => 'indigo'],
            $this->entry_date !== null => ['label' => 'Arrived', 'color' => 'violet'],
            ! $batch->isWithFwcms() => null,
            $this->visaPrintedAt() !== null => ['label' => 'Still to arrive', 'color' => 'sky'],
            default => ['label' => 'Waiting for visa', 'color' => 'amber'],
        };
    }

    // ----- What CLAB pays for them -----

    /**
     * Those a payment for $purpose (PaymentRequest::PURPOSES) can be asked for now: at a stage it is paid at (PAID_FOR_AT,
     * or the $stages of it given), not past it, and on no request for it that isn't rejected or cancelled.
     *
     * @param  ?list<string>  $stages
     * @return Builder<self>
     */
    public static function waitingToBePaidFor(string $purpose, ?array $stages = null): Builder
    {
        return static::query()
            ->whereHas('batch', fn (Builder $batch) => $batch->whereIn('vdr_batches.status', self::STAGES))
            ->where(function (Builder $query) use ($purpose, $stages) {
                foreach ($stages ?? self::PAID_FOR_AT[$purpose] as $stage) {
                    $query->orWhere(fn (Builder $worker) => $worker->atStage($stage));
                }
            })
            ->when($purpose === 'lanjutan', fn (Builder $query) => $query->whereNull('vdr_batch_workers.plks_paid_at'))
            ->when($purpose === 'green_card', fn (Builder $query) => $query->whereNull('vdr_batch_workers.green_card_processed_at'))
            ->whereDoesntHave('paymentRequests', fn (Builder $request) => $request->where('purpose', $purpose)->whereNotIn('payment_requests.status', PaymentRequest::DROPPED_STAGES));
    }

    /**
     * Whether they are one of those waitingToBePaidFor() finds, in a batch still with FWCMS.
     *
     * @param  ?list<string>  $stages
     */
    public function canBePaidFor(string $purpose, ?array $stages = null): bool
    {
        return in_array($this->stage(), $stages ?? self::PAID_FOR_AT[$purpose], true) && ! $this->hasPaymentFor($purpose)
            && ! ($purpose === 'lanjutan' && $this->plks_paid_at !== null) && ! ($purpose === 'green_card' && $this->green_card_processed_at !== null);
    }

    /** They have their PLKS, and their green card is still to be processed with CIDB. */
    public function isAtGreenCard(): bool
    {
        return $this->stage() === 'jim_received' && $this->green_card_processed_at === null;
    }

    /** Where the payment they wait for stands, after JIM or for their green card: "To request PLKS payment", "PLKS paid", "GC payment in approval", "To process GC/TP". Null at any other time. */
    public function paymentStanding(): ?string
    {
        return match (true) {
            $this->stage() === 'jim_submitted' => $this->plks_paid_at !== null ? 'PLKS paid' : $this->paymentLabel('lanjutan', 'PLKS payment'),
            $this->isAtGreenCard() => $this->greenCardTransferredOn() !== null ? 'To process GC/TP' : $this->paymentLabel('green_card', 'GC payment'),
            default => null,
        };
    }

    /** Why they can't be taken out of what is paid for, or null: they are on a payment request that isn't paid yet, which would still pay for them. */
    public function openPaymentProblem(): ?string
    {
        $request = $this->paymentRequests->first(fn (PaymentRequest $request) => $request->isOpen());

        return $request ? "{$this->name} is on payment request {$request->reference_no}, not paid yet. Cancel it first, then ask again for the others on it." : null;
    }

    /** Outsource: CLAB's contract was made for them. */
    public function hasContract(): bool
    {
        return $this->contract_generated_at !== null;
    }

    /** The paper their contract is printed on, one for each period, planned or final (VdrBatch::letterParts()). Needs a contract. */
    public function contractPart(): string
    {
        return implode('-', [$this->contract_starts_at->format('Ymd'), $this->contract_months, $this->handed_over_at ? 'final' : 'planned']);
    }

    /** The last day of their contract: planned until the handover, whose date starts it. */
    public function contractEndsAt(): ?CarbonInterface
    {
        return $this->contract_starts_at ? OutsourceContract::end($this->contract_starts_at, $this->contract_months) : null;
    }

    /**
     * What the worker brings into Labour at handover: their biodata, and their VDR application (quota approval, FWCMS
     * reference, Calling Visa). Needs batch. Their trade comes separately (labourTrades): a worker's trades are kept on
     * their own rows.
     *
     * @return array<string, mixed>
     */
    public function labourAttributes(): array
    {
        return [
            'name' => $this->name,
            'passport_no' => $this->passport_no,
            'nationality' => $this->nationality,
            'gender' => $this->gender === 'F' ? 'female' : 'male',
            'date_of_birth' => $this->date_of_birth,
            'place_of_birth' => $this->place_of_birth,
            'passport_issue_place' => $this->passport_issue_place,
            'passport_expires_at' => $this->passport_expires_at,
            'home_address' => $this->home_address,
            'next_of_kin_name' => $this->next_of_kin_name,
            'next_of_kin_relationship' => $this->next_of_kin_relationship,
            'salary' => $this->salary,
            'recruiter_id' => $this->recruiter_id,
            'biodata_type' => $this->biodata_type,
            'source_country' => $this->batch->country,
            'quota_approval_no' => $this->quota_approval_no,
            'fwcms_ref' => $this->fwcms_ref,
            'cv_receipt_no' => $this->cv_receipt_no,
            'cv_expires_at' => $this->cv_expires_at,
            'cv_fee_paid_at' => $this->cv_fee_paid_at,
            'entered_at' => $this->entry_date,
        ];
    }

    /**
     * The trade the worker brings into Labour at handover, if any.
     *
     * @return list<string>
     */
    public function labourTrades(): array
    {
        return array_filter([$this->trade]);
    }

    public function biodataTypeLabel(): string
    {
        return VdrBiodata::TYPES[$this->biodata_type] ?? strtoupper($this->biodata_type);
    }

    public function biodataTypeColor(): string
    {
        return VdrBiodata::TYPE_COLORS[$this->biodata_type] ?? 'zinc';
    }
}
