<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One paid CLAB membership term (1–12 years). */
class MembershipRenewal extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'starts_at' => 'date',
            'ends_at' => 'date',
            'paid_at' => 'date',
            'amount' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::created(fn (self $renewal) => $renewal->assignInvoiceNo());
    }

    /** INV-YYYY-#####. Called on create; seeders call it directly because they run without model events. */
    public function assignInvoiceNo(): void
    {
        $this->updateQuietly(['invoice_no' => sprintf('INV-%d-%05d', $this->paid_at->year, $this->id)]);
    }

    public function contractor(): BelongsTo
    {
        return $this->belongsTo(Contractor::class);
    }

    /** upcoming (paid ahead), current, lapsed (latest term, now ended) or completed. */
    public function status(bool $latest): string
    {
        return match (true) {
            $this->starts_at->isFuture() => 'upcoming',
            $this->ends_at->gte(today()) => 'current',
            $latest => 'lapsed',
            default => 'completed',
        };
    }

    public function termLabel(): string
    {
        return $this->years.' '.str('year')->plural($this->years);
    }
}
