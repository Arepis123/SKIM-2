<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A recruitment agency in a source country. The recruitment system names it on each candidate's biodata; the batch
 * worker made from the biodata, and the worker they become in Labour, keep it.
 */
class Recruiter extends Model
{
    protected $guarded = [];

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
}
