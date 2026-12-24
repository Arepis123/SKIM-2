<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A worker applied for in a VDR batch: a copy of their biodata, then their FWCMS reference, entry date,
 * Calling Visa (receipt, expiry and the date its fee was paid) and whether they turned up (PTM: Pekerja Tidak Masuk, did not come on the arrival date).
 * Each one uses one place in the workorder's quota, PTM included. At handover, each one who came becomes a
 * worker in Labour (labourWorker).
 */
class VdrBatchWorker extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['entry_date' => 'date', 'cv_expires_at' => 'date', 'cv_fee_paid_at' => 'date', 'is_ptm' => 'boolean'];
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

    /**
     * What the worker brings into Labour at handover: their biodata as the recruitment system supplied it, and their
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
