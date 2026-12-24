<?php

namespace App\Models\Concerns;

use App\Models\DoneMark;
use App\Models\User;
use App\Support\StatusLists;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Closing an application off for audit, as legacy's close tick did. CLAB's rule: it is ticked as done on its own when
 * its process ends (completed, rejected, closed or cancelled), by whoever took that last step, with what the step
 * recorded as the remark (closeOff()). It is then locked: the record can't change (the model refuses), and its pages
 * refuse documents and tracking log notes, until a Super Admin undoes it with a reason. Staff who open its module
 * (MODULE) then mark it as done again once it is put right. Each mark and undo is kept in doneMarks.
 *
 * The model has MODULE, ENDED_STAGES and done_at, done_by, done_user_id and done_note columns, and says below what is
 * particular to it.
 */
trait CanBeMarkedDone
{
    /** All that marking it done, or undoing it, changes on the record. */
    private const DONE_COLUMNS = ['done_at', 'done_by', 'done_user_id', 'done_note', 'updated_at'];

    /** Its process is over: completed, rejected, closed or cancelled. */
    abstract public function hasEnded(): bool;

    /** What the application is called in messages: "Batch 569", "Transfer LT-2612-00014". */
    abstract public function doneName(): string;

    /**
     * The step that ended it, as kept on record: who took it, when, and what it said. For ticking applications
     * that ended before the tick was automatic (closeOffEnded()).
     *
     * @return array{by: User|string|null, at: ?CarbonInterface, remark: ?string}
     */
    abstract protected function endingStep(): array;

    /** The module's own history, if it keeps one: the tracking log. */
    protected function logDone(string $text, string $by): void {}

    public static function bootCanBeMarkedDone(): void
    {
        static::updating(function (Model $record): void {
            if ($record->getOriginal('done_at') !== null && array_diff(array_keys($record->getDirty()), self::DONE_COLUMNS) !== []) {
                throw new LogicException($record->lockedMessage());
            }
        });

        static::deleting(function (Model $record): void {
            if ($record->isDone()) {
                throw new LogicException($record->lockedMessage());
            }
        });
    }

    public function initializeCanBeMarkedDone(): void
    {
        $this->mergeCasts(['done_at' => 'datetime']);
    }

    /** Every time it was marked done or undone, newest first. */
    public function doneMarks(): MorphMany
    {
        return $this->morphMany(DoneMark::class, 'subject')->latest('id');
    }

    public function isDone(): bool
    {
        return $this->done_at !== null;
    }

    /**
     * Ended and not done, which (as ending ticks it) means a Super Admin undid it: the members of its Mark as done list
     * (StatusLists), and Super Admin, mark it as done again; those who may change the module when it has no list.
     */
    public function canMarkDone(User $user): bool
    {
        $list = StatusLists::keyFor(static::class, 'mark_done');

        return ! $this->isDone() && $this->hasEnded() && ($list ? StatusLists::allows($list, $user) : $user->canEdit(static::MODULE));
    }

    public function canUndoDone(User $user): bool
    {
        return $this->isDone() && $user->isSuperAdmin();
    }

    public function markDone(User $by, ?string $remark = null): void
    {
        abort_unless($this->canMarkDone($by), 403);
        $remark = trim((string) $remark) ?: null;

        DB::transaction(fn () => $this->recordDone($by, $remark, now(), 'Marked as done: locked for audit.'.($remark ? " Remark: {$remark}" : '')));
    }

    /** A Super Admin unlocks it, so it can be put right; the reason stays in doneMarks. */
    public function undoDone(User $by, string $reason): void
    {
        abort_unless($this->canUndoDone($by), 403);
        $reason = trim($reason);

        DB::transaction(function () use ($by, $reason) {
            $this->update(['done_at' => null, 'done_by' => null, 'done_user_id' => null, 'done_note' => null]);
            $this->doneMarks()->create(['action' => 'undone', 'user_id' => $by->id, 'by' => $by->name, 'note' => $reason]);
            $this->logDone("Done undone by a Super Admin: unlocked. Reason: {$reason}", $by->name);
        });
        $this->unsetRelation('doneMarks');
    }

    /**
     * Ticks every application of this kind that ended before ending ticked it, from the step that ended it (endingStep()),
     * as if it was ticked then. One a Super Admin undid is left for staff to mark again. Returns how many were ticked.
     */
    public static function closeOffEnded(): int
    {
        $ticked = 0;
        static::query()->whereNull('done_at')->whereIn('status', static::ENDED_STAGES)->whereDoesntHave('doneMarks')
            ->chunkById(200, function (Collection $records) use (&$ticked) {
                foreach ($records as $record) {
                    $step = $record->endingStep();
                    $record->recordDone($step['by'], $step['remark'], $step['at'] ?? $record->updated_at);
                    $ticked++;
                }
            });

        return $ticked;
    }

    /** For actions on what is kept under it (documents, the tracking log): refused once it is done. */
    public function ensureNotDone(): void
    {
        abort_if($this->isDone(), 403, $this->lockedMessage());
    }

    public function lockedMessage(): string
    {
        return "{$this->doneName()} is marked as done, so it is locked. A Super Admin can undo that.";
    }

    /**
     * Its process just ended: ticked as done, by whoever took that last step ($by), with what the step said (already
     * on its history, so not said again there). Called last in the step's transaction, as nothing on it can change after.
     */
    protected function closeOff(User|string $by, ?string $remark): void
    {
        $this->recordDone($by, $remark, now());
    }

    /** Marks it done at $at, and says so in the module's history ($log), if any. */
    private function recordDone(User|string|null $by, ?string $remark, CarbonInterface $at, ?string $log = null): void
    {
        $name = $by instanceof User ? $by->name : ($by ?: 'SKIM');
        $userId = $by instanceof User ? $by->id : null;
        $remark = $remark !== null ? str($remark)->squish()->limit(255, '')->toString() : null;

        $this->update(['done_at' => $at, 'done_by' => $name, 'done_user_id' => $userId, 'done_note' => $remark]);
        $this->doneMarks()->create(['action' => 'done', 'user_id' => $userId, 'by' => $name, 'note' => $remark, 'created_at' => $at, 'updated_at' => $at]);
        if ($log !== null) {
            $this->logDone($log, $name);
        }
        $this->unsetRelation('doneMarks');
    }
}
