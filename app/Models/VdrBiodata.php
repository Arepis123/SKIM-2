<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A candidate's biodata, supplied by the recruitment system (the prototype keeps a copy), with what the legacy
 * "Add Labour in Batch" form held: place of birth, passport, home address, next of kin and salary. OWN biodata is the
 * contractor's own candidate, so only that contractor can apply for them; CLAB biodata is CLAB's candidate,
 * open to any contractor. A candidate can be applied for in one batch only.
 */
class VdrBiodata extends Model
{
    protected $table = 'vdr_biodata';

    protected $guarded = [];

    public const TYPES = ['own' => 'OWN', 'clab' => 'CLAB'];

    /** Source countries CLAB brings construction workers from. */
    public const COUNTRIES = ['Indonesia', 'Bangladesh', 'Nepal', 'Myanmar', 'India', 'Vietnam'];

    protected function casts(): array
    {
        return ['date_of_birth' => 'date', 'passport_expires_at' => 'date', 'salary' => 'decimal:2', 'received_at' => 'date'];
    }

    public function contractor(): BelongsTo
    {
        return $this->belongsTo(Contractor::class);
    }

    public function recruiter(): BelongsTo
    {
        return $this->belongsTo(Recruiter::class);
    }

    /** The batch worker made from this biodata, once applied for. */
    public function batchWorker(): HasOne
    {
        return $this->hasOne(VdrBatchWorker::class);
    }

    /** Candidates from $country that $workorder's contractor can still apply for: theirs or CLAB's, not in a batch yet. */
    public function scopeAvailableFor(Builder $query, VdrWorkorder $workorder, string $country): Builder
    {
        return $query->where('nationality', $country)
            ->whereDoesntHave('batchWorker')
            ->where(fn ($q) => $q->where('type', 'clab')
                ->orWhere(fn ($q) => $q->where('type', 'own')->where('contractor_id', $workorder->contractor_id)));
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->type] ?? strtoupper($this->type);
    }
}
