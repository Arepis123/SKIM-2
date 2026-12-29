<?php

namespace App\Models;

use Database\Factories\RecruiterFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A recruitment agency in a source country. Staff name it on a candidate's biodata, if they came from one; the batch
 * worker made from the biodata, and the worker they become in Labour, keep it. Super Admin keep the list in
 * Configuration > Labour > Recruiters; a hidden one is no longer offered on a worker's or a candidate's details.
 */
class Recruiter extends Model
{
    /** @use HasFactory<RecruiterFactory> */
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /** The recruiter called $name, added (in $country) if there is none yet. */
    public static function named(string $name, ?string $country = null): self
    {
        return self::firstOrCreate(['name' => trim($name)], ['country' => $country]);
    }

    /** "PT Bina Insan Mandiri · Indonesia". */
    public function optionLabel(): string
    {
        return $this->country ? "{$this->name} · {$this->country}" : $this->name;
    }

    public function workers(): HasMany
    {
        return $this->hasMany(Worker::class);
    }

    public function biodata(): HasMany
    {
        return $this->hasMany(VdrBiodata::class);
    }

    public function batchWorkers(): HasMany
    {
        return $this->hasMany(VdrBatchWorker::class);
    }
}
