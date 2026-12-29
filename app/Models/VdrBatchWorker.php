<?php

namespace App\Models;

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
 * Where each stands follows from these dates (stage()).
 * Each one uses one place in the workorder's quota, PTM included, unless the batch was rejected in approval and its places
 * given back. Their details can change while the batch is a draft. At handover, each one who came becomes a worker in Labour
 * (labourWorker). Someone who will not come, or came and has left since, can be applied for again (passportProblem()).
 */
class VdrBatchWorker extends Model
{
    protected $guarded = [];

    /** Where a worker can stand from FWCMS until their green card, in order: stages of the batch too (VdrBatch::STAGES). */
    public const STAGES = ['submitted', 'visa_approved', 'arrived', 'handed_over', 'jim_submitted', 'jim_received'];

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
            'jim_submitted_at' => 'date', 'green_card_processed_at' => 'date', 'green_card_received_at' => 'date', 'no_green_card_at' => 'date',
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

    /** Outsource: CLAB's contract was made for them. */
    public function hasContract(): bool
    {
        return $this->contract_generated_at !== null;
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
