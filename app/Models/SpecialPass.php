<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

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

    /** The worker in PLKS renewals this pass is linked to (PermitRenewalWorker::specialPass). */
    public function renewalWorkers(): HasMany
    {
        return $this->hasMany(PermitRenewalWorker::class)->orderBy('id');
    }

    /**
     * Made in the contractor's Special Pass tab: linked to the worker in a renewal they haven't gone to JIM in yet,
     * unless an open pass (isOpen) is linked there already, and noted in that renewal's tracking log.
     */
    public function linkToRenewals(string $by): void
    {
        if (! $this->worker_id) {
            return;
        }

        PermitRenewalWorker::with('renewal', 'specialPass.application')->where('worker_id', $this->worker_id)->get()
            ->filter(fn (PermitRenewalWorker $line) => $line->isBeforeJim() && ! $line->hasOpenSpecialPass())
            ->each(function (PermitRenewalWorker $line) use ($by) {
                $line->update(['special_pass_id' => $this->id]);
                PermitRenewalLog::event($line->renewal, "Linked {$line->name} to their Special Pass {$this->application->reference_no}, applied for in the contractor's Special Pass tab.", $by);
            });
    }

    /** Left out of its application's draft, so never issued: deleted, and noted in the tracking log of each renewal it was linked to. */
    public function leaveOut(string $by): void
    {
        foreach ($this->renewalWorkers()->with('renewal')->get() as $line) {
            $line->update(['special_pass_id' => null]);
            PermitRenewalLog::event($line->renewal, "{$line->name} was left out of Special Pass {$this->application->reference_no}, so it is no longer linked here.", $by);
        }

        $this->delete();
    }

    /** Same statuses as an application; a pass can also be cancelled on its own. */
    public function status(): string
    {
        if ($this->cancelled) {
            return 'cancelled';
        }

        $appStatus = $this->application->status();

        if (in_array($appStatus, ['draft', 'pending', 'cancelled'], true) || ! $this->expires_at) {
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

    /** On a draft, pending or in force, so the worker can't be put on another application. */
    public function isOpen(): bool
    {
        return in_array($this->status(), SpecialPassApplication::OPEN_STATUSES, true);
    }

    /**
     * The open pass (isOpen) of each of these workers: the latest, if a worker has more than one.
     *
     * @param  iterable<?int>  $workerIds  Labour worker IDs
     * @return Collection<int, self> by worker ID
     */
    public static function openFor(iterable $workerIds): Collection
    {
        return static::with('application')->whereIn('worker_id', collect($workerIds)->filter()->unique()->values())
            ->where('cancelled', false)->latest('id')->get()
            ->filter(fn (self $pass) => $pass->isOpen())->unique('worker_id')->keyBy('worker_id');
    }

    /** "SPA-2026-00061 · Pending approval": the application and where the pass stands. */
    public function summary(): string
    {
        return $this->application->reference_no.' · '.$this->statusLabel();
    }
}
