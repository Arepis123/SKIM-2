<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A worker in a PLKS renewal, as they stood when the application was made (the legacy "List of FCL"), with a new
 * passport if they brought one, the permit date applied for, and what JIM decided (outcome: renewed or not_renewed).
 */
class PermitRenewalWorker extends Model
{
    protected $guarded = [];

    public const OUTCOMES = [
        'renewed' => ['label' => 'Renewed', 'color' => 'green'],
        'not_renewed' => ['label' => 'Not renewed', 'color' => 'red'],
    ];

    protected function casts(): array
    {
        return [
            'date_of_birth' => 'date', 'new_passport_expires_at' => 'date',
            'permit_expires_at' => 'date', 'new_permit_expires_at' => 'date',
        ];
    }

    public function renewal(): BelongsTo
    {
        return $this->belongsTo(PermitRenewal::class, 'permit_renewal_id');
    }

    /** The worker's record in Labour. */
    public function labourWorker(): BelongsTo
    {
        return $this->belongsTo(Worker::class, 'worker_id');
    }

    public function outcomeLabel(): ?string
    {
        return self::OUTCOMES[$this->outcome]['label'] ?? null;
    }

    public function outcomeColor(): string
    {
        return self::OUTCOMES[$this->outcome]['color'] ?? 'zinc';
    }

    /** Whether the permit had already expired when the application was made. */
    public function wasExpired(): bool
    {
        return (bool) $this->permit_expires_at?->lt($this->renewal->submitted_at);
    }
}
