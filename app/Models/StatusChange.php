<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StatusChange extends Model
{
    protected $table = 'contractor_status_changes';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['changed_at' => 'datetime'];
    }

    public function contractor(): BelongsTo
    {
        return $this->belongsTo(Contractor::class);
    }

    public function label(?string $status): string
    {
        return Contractor::STATUSES[$status]['label'] ?? '—';
    }

    public function color(?string $status): string
    {
        return Contractor::STATUSES[$status]['color'] ?? 'zinc';
    }
}
