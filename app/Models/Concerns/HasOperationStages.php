<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;

/**
 * Used by local transfers (PLKS renewals have an approval chain of their own): a STAGES constant
 * (key => label, color) ending with the closed stages: 'completed', 'rejected' and, where it applies, 'cancelled'.
 */
trait HasOperationStages
{
    /** Stages an application can end in. */
    public const CLOSED_STAGES = ['completed', 'rejected', 'cancelled'];

    protected function casts(): array
    {
        return ['submitted_at' => 'date', 'completed_at' => 'date'];
    }

    /** Stages still being worked on (everything except the closed ones). */
    public static function openStages(): array
    {
        return array_values(array_diff(array_keys(static::STAGES), self::CLOSED_STAGES));
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn($query->qualifyColumn('status'), static::openStages());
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
