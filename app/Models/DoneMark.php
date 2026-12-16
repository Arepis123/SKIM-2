<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * One time an application was marked as done (with the remark), or a Super Admin undid it (with the reason). Kept for
 * audit; see CanBeMarkedDone.
 */
class DoneMark extends Model
{
    protected $guarded = [];

    /** The VDR batch, PLKS renewal or local transfer. */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    public function isUndo(): bool
    {
        return $this->action === 'undone';
    }
}
