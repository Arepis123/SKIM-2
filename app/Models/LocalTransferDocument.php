<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A document kept on a local transfer (letters from the contractors, the signed contract and the like), as uploaded.
 */
class LocalTransferDocument extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['uploaded_at' => 'datetime'];
    }

    public function transfer(): BelongsTo
    {
        return $this->belongsTo(LocalTransfer::class, 'local_transfer_id');
    }

    public function sizeForHumans(): string
    {
        return $this->size >= 1048576
            ? number_format($this->size / 1048576, 1).' MB'
            : max(1, round($this->size / 1024)).' KB';
    }

    public function extension(): string
    {
        return strtoupper(pathinfo($this->file_name, PATHINFO_EXTENSION));
    }
}
