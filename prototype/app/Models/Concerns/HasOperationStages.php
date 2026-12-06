<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;

/**
 * Shared by VDR applications, permit renewals and local transfers: a STAGES constant
 * (key => label, color) whose last two entries are 'completed' and 'rejected'.
 */
trait HasOperationStages
{
    protected function casts(): array
    {
        return ['submitted_at' => 'date', 'completed_at' => 'date'];
    }

    /** Stages still being worked on (everything except completed and rejected). */
    public static function openStages(): array
    {
        return array_values(array_diff(array_keys(static::STAGES), ['completed', 'rejected']));
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', static::openStages());
    }

    public function stageLabel(): string
    {
        return static::STAGES[$this->status]['label'] ?? ucfirst($this->status);
    }

    public function stageColor(): string
    {
        return static::STAGES[$this->status]['color'] ?? 'zinc';
    }
}
