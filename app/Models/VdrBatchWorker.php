<?php

namespace App\Models;

use App\Support\OutsourceContract;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A worker applied for in a VDR batch: a copy of their biodata, then their FWCMS reference, entry date,
 * Calling Visa (receipt, when it was printed, expiry and the date its fee was paid) and whether they turned up (PTM: Pekerja Tidak Masuk, one who will not come).
 * Their eVisa (submitted, then printed) and work permit (PLKS, printed) have dates of their own too: each is recorded
 * worker by worker, and the VDR dashboard counts them (VdrProgress). So are their arrival (entry_date) or not turning up
 * (ptm_at), their handover and, outsourced, the contract made before it: the workers of a batch come on different dates.
 * One who leaves after the handover, before their PLKS, gets none: no_plks_at says since when, no_plks_reason why.
 * Where each stands follows from these dates (stage()).
 * Each one uses one place in the workorder's quota, PTM included, unless the batch was rejected in approval and its places
 * given back: they are then no longer tied to their biodata, which another batch can use. At handover, each one who came becomes a
 * worker in Labour (labourWorker).
 */
class VdrBatchWorker extends Model
{
    protected $guarded = [];

    /** Where a worker can stand from FWCMS until their PLKS, in order: stages of the batch too (VdrBatch::STAGES). */
    public const STAGES = ['submitted', 'visa_approved', 'arrived', 'handed_over'];

    protected function casts(): array
    {
        return [
            'entry_date' => 'date', 'cv_expires_at' => 'date', 'cv_fee_paid_at' => 'date', 'is_ptm' => 'boolean', 'ptm_at' => 'date',
            'cv_printed_at' => 'date', 'evisa_submitted_at' => 'date', 'evisa_printed_at' => 'date', 'plks_printed_at' => 'date', 'no_plks_at' => 'date',
            'handed_over_at' => 'date', 'contract_starts_at' => 'date', 'contract_generated_at' => 'datetime',
        ];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(VdrBatch::class, 'vdr_batch_id');
    }

    public function biodata(): BelongsTo
    {
        return $this->belongsTo(VdrBiodata::class, 'vdr_biodata_id');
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
     * The stage they wait at (STAGES), by their own dates: for a visa, to arrive, for their handover or for their PLKS.
     * Null once nothing is left to wait for: their PLKS is printed, none will come, or they did not turn up.
     */
    public function stage(): ?string
    {
        return match (true) {
            $this->is_ptm, $this->plks_printed_at !== null, $this->no_plks_at !== null => null,
            // Their record in Labour, which the PLKS goes on, was deleted
            $this->handed_over_at !== null => $this->worker_id ? 'handed_over' : null,
            $this->entry_date !== null => 'arrived',
            $this->visaPrintedAt() !== null => 'visa_approved',
            default => 'submitted',
        };
    }

    /** Workers waiting at $stage (STAGES), as stage() tells. */
    public function scopeAtStage(Builder $query, string $stage): Builder
    {
        $query->where('vdr_batch_workers.is_ptm', false)->whereNull(['vdr_batch_workers.plks_printed_at', 'vdr_batch_workers.no_plks_at']);
        if ($stage === 'handed_over') {
            return $query->whereNotNull('vdr_batch_workers.handed_over_at')->whereNotNull('vdr_batch_workers.worker_id');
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
            $this->plks_printed_at !== null => ['label' => 'PLKS printed', 'color' => 'green'],
            $this->no_plks_at !== null => ['label' => 'No PLKS', 'color' => 'zinc'],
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
     * What the worker brings into Labour at handover: their biodata as a candidate, and their
     * VDR application (quota approval, FWCMS reference, Calling Visa). Needs biodata and batch. Their trade comes
     * separately (labourTrades): a worker's trades are kept on their own rows.
     *
     * @return array<string, mixed>
     */
    public function labourAttributes(): array
    {
        $biodata = $this->biodata;

        return [
            'name' => $this->name,
            'passport_no' => $this->passport_no,
            'nationality' => $this->nationality,
            'gender' => $biodata?->gender === 'F' ? 'female' : 'male',
            'date_of_birth' => $biodata?->date_of_birth,
            'place_of_birth' => $biodata?->place_of_birth,
            'passport_issue_place' => $biodata?->passport_issue_place,
            'passport_expires_at' => $biodata?->passport_expires_at,
            'home_address' => $biodata?->home_address,
            'next_of_kin_name' => $biodata?->next_of_kin_name,
            'next_of_kin_relationship' => $biodata?->next_of_kin_relationship,
            'salary' => $biodata?->salary,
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
     * The trade the worker brings into Labour at handover: the one on their biodata (a candidate has one), if any.
     *
     * @return list<string>
     */
    public function labourTrades(): array
    {
        return array_filter([$this->biodata?->trade]);
    }

    public function biodataTypeLabel(): string
    {
        return VdrBiodata::TYPES[$this->biodata_type] ?? strtoupper($this->biodata_type);
    }
}
