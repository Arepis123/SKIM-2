<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One worker's special pass, issued when its application is approved. */
class SpecialPass extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'issued_at' => 'date',
            'expires_at' => 'date',
            'cancelled' => 'boolean',
        ];
    }

    public function contractor(): BelongsTo
    {
        return $this->belongsTo(Contractor::class);
    }

    public function application(): BelongsTo
    {
        return $this->belongsTo(SpecialPassApplication::class, 'application_id');
    }

    public function worker(): BelongsTo
    {
        return $this->belongsTo(Worker::class);
    }

    /** Same statuses as an application; a pass can also be cancelled on its own. */
    public function status(): string
    {
        if ($this->cancelled) {
            return 'cancelled';
        }

        $appStatus = $this->application->status();

        if (in_array($appStatus, ['pending', 'cancelled'], true) || ! $this->expires_at) {
            return $appStatus;
        }

        return match (true) {
            $this->expires_at->lt(today()) => 'expired',
            $this->expires_at->lte(today()->addDays(7)) => 'expiring',
            default => 'active',
        };
    }

    public function statusLabel(): string
    {
        return SpecialPassApplication::STATUSES[$this->status()]['label'];
    }

    public function statusColor(): string
    {
        return SpecialPassApplication::STATUSES[$this->status()]['color'];
    }

    /** Pending or in force, so the worker can't be put on another application. */
    public function isOpen(): bool
    {
        return in_array($this->status(), ['pending', 'awaiting_letter', 'active', 'expiring'], true);
    }
}
