<?php

namespace App\Models;

use App\Notifications\ApprovalRequested;
use App\Notifications\StandInNotice;
use Carbon\CarbonInterface;
use Database\Factories\ApprovalDelegationFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * A period an approver is away, and the one user who stands in for them (Settings > Away, or Super Admin in
 * Configuration > Stand-Ins). From its first day to its last, both may decide what waits at the approver's steps, the
 * first decision counting; the stand-in's is marked so. Nothing is reassigned: before and after, the steps are the
 * approver's alone.
 *
 * Who may stand in (problemFor) is checked when it is set and again at every decision. Never handed on: a stand-in's
 * own stand-in decides nothing for the first approver. A period isn't changed once set, only ended (end), and is kept
 * for good.
 */
class ApprovalDelegation extends Model
{
    /** @use HasFactory<ApprovalDelegationFactory> */
    use HasFactory;

    protected $guarded = [];

    /** The most days from its first to its last. */
    public const MAX_DAYS = 100;

    /** How a period stands today (status). */
    public const STATUSES = [
        'now' => ['label' => 'Now', 'color' => 'green'],
        'upcoming' => ['label' => 'Upcoming', 'color' => 'sky'],
        'over' => ['label' => 'Over', 'color' => 'zinc'],
        'ended' => ['label' => 'Ended early', 'color' => 'zinc'],
        'cancelled' => ['label' => 'Cancelled', 'color' => 'zinc'],
    ];

    protected function casts(): array
    {
        return ['starts_on' => 'date', 'ends_on' => 'date', 'ended_at' => 'datetime', 'opened_at' => 'datetime', 'closed_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> who is away */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approver_id');
    }

    /** @return BelongsTo<User, $this> who decides for them meanwhile */
    public function standIn(): BelongsTo
    {
        return $this->belongsTo(User::class, 'stand_in_id');
    }

    /** Those in force today: the first and the last day included. */
    public function scopeCurrent(Builder $query): Builder
    {
        return $query->notOver()->whereDate('starts_on', '<=', today());
    }

    /** Those in force today or still to come. */
    public function scopeNotOver(Builder $query): Builder
    {
        return $query->whereNull('ended_at')->whereDate('ends_on', '>=', today());
    }

    public function isCurrent(): bool
    {
        return $this->ended_at === null && $this->starts_on->lte(today()) && $this->ends_on->gte(today());
    }

    /** Ended, or past its last day. */
    public function isOver(): bool
    {
        return $this->ended_at !== null || $this->ends_on->lt(today());
    }

    /** How it stands today (a STATUSES key). Ended before its first day, it was cancelled. */
    public function status(): string
    {
        return match (true) {
            $this->ended_at !== null => $this->ended_at->lt($this->starts_on) ? 'cancelled' : 'ended',
            $this->ends_on->lt(today()) => 'over',
            $this->starts_on->gt(today()) => 'upcoming',
            default => 'now',
        };
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status()]['label'];
    }

    public function statusColor(): string
    {
        return self::STATUSES[$this->status()]['color'];
    }

    /** "2 Mar 2027 to 13 Mar 2027", or the one day. */
    public function dates(): string
    {
        return $this->starts_on->equalTo($this->ends_on)
            ? $this->starts_on->format('d M Y')
            : $this->starts_on->format('d M Y').' to '.$this->ends_on->format('d M Y');
    }

    /**
     * The approval steps $approver has, which a stand-in would decide: those in use, and those since taken off the
     * setup that requests still wait at.
     *
     * @return Collection<int, ApprovalFlowStep>
     */
    public static function stepsOf(User $approver): Collection
    {
        return $approver->flowSteps()->with('flow')->get()
            ->filter(fn (ApprovalFlowStep $step) => $step->retired_at === null || $step->waitingRequests()->exists())->values();
    }

    /**
     * The approvers a stand-in can be named for: those with a step (stepsOf), still active or not, by name.
     *
     * @return Collection<int, User>
     */
    public static function approvers(): Collection
    {
        return User::whereHas('flowSteps')->orderBy('name')->get()->filter(fn (User $user) => self::stepsOf($user)->isNotEmpty())->values();
    }

    /**
     * Why $standIn couldn't decide for $approver, or null: only an active Staff or Management user other than them, who
     * opens each of $modules (viewing only is enough) and, for the CEO, whose position is General Manager. The CEO
     * needs no module; their stand-in does. $until: the last day they would stand in, which their access must cover.
     *
     * @param  iterable<string>  $modules  User::MODULES keys
     */
    public static function problemFor(User $approver, User $standIn, iterable $modules, ?CarbonInterface $until = null): ?string
    {
        if ($standIn->is($approver)) {
            return "{$standIn->name} can't stand in for themselves.";
        }
        if (! in_array($standIn->role, [User::ROLE_STAFF, User::ROLE_MANAGEMENT], true)) {
            return "{$standIn->name} is a Super Admin, who can decide any step already.";
        }
        if ($approver->rank === 'ceo' && $standIn->rank !== 'general_manager') {
            return "{$standIn->name}'s position isn't General Manager, as the CEO's stand-in's must be.";
        }
        if ($problem = $standIn->approvalProblem(null)) {
            return $problem;
        }

        foreach ($modules as $module) {
            if (! $standIn->canOpen($module)) {
                return "{$standIn->name} doesn't open ".User::MODULES[$module].'.';
            }
        }

        return $until && $standIn->access_until?->lt($until)
            ? "{$standIn->name}'s access ends on {$standIn->access_until->format('d M Y')}, before the last day."
            : null;
    }

    /** Whether its stand-in may decide the approver's steps of $flow today. */
    public function covers(ApprovalFlow $flow): bool
    {
        return $this->coversType($flow->type);
    }

    /** The same, by the kind of application (an ApprovalFlow::TYPES key). */
    public function coversType(string $type): bool
    {
        return $this->isCurrent() && self::problemFor($this->approver, $this->standIn, [ApprovalFlow::TYPES[$type]['module']]) === null;
    }

    /** Why its stand-in couldn't decide every step of the approver's on every day left of it, or null. */
    public function problem(): ?string
    {
        return self::problemFor($this->approver, $this->standIn, self::modulesOf($this->approver), $this->ends_on);
    }

    /**
     * The modules a stand-in for $approver needs to open: each of their steps', in menu order.
     *
     * @return list<string>
     */
    public static function modulesOf(User $approver): array
    {
        $needed = self::stepsOf($approver)->map(fn (ApprovalFlowStep $step) => $step->flow->module())->all();

        return array_values(array_intersect(array_keys(User::MODULES), $needed));
    }

    /** The kinds of application $approver has a step in, which their stand-in decides, in words: "Special Pass applications and leave applications". */
    public static function kindsOf(User $approver): string
    {
        return self::stepsOf($approver)->map(fn (ApprovalFlowStep $step) => $step->flow->label())->unique()
            ->map(fn (string $label) => (Str::startsWith($label, ['Special Pass', 'VDR', 'PLKS', 'FOMEMA', 'Lanjutan']) ? $label : Str::lcfirst($label)).'s')->join(', ', ' and ');
    }

    /**
     * Who could stand in for $approver until $until, by name.
     *
     * @return Collection<int, User>
     */
    public static function eligibleFor(User $approver, ?CarbonInterface $until = null): Collection
    {
        $modules = self::modulesOf($approver);

        return User::active()->whereIn('role', [User::ROLE_STAFF, User::ROLE_MANAGEMENT])->orderBy('name')->get()
            ->filter(fn (User $user) => self::problemFor($approver, $user, $modules, $until) === null)->values();
    }

    /**
     * $approver is away from $from to $until and $standIn stands in, set by $by: everyone it concerns is told
     * (StandInNotice), and from today it starts at once (open).
     *
     * @throws ValidationException for dates or a stand-in that can't be (keys: dates, standIn)
     */
    public static function set(User $approver, User $standIn, CarbonInterface $from, CarbonInterface $until, string $reason, User $by): self
    {
        $period = DB::transaction(function () use ($approver, $standIn, $from, $until, $reason, $by) {
            // One at a time for an approver, so two set at once can't overlap
            User::whereKey($approver->id)->lockForUpdate()->first();
            self::check($approver, $standIn, $from, $until);

            return static::create([
                'approver_id' => $approver->id, 'approver_name' => $approver->name, 'stand_in_id' => $standIn->id, 'stand_in_name' => $standIn->name,
                'starts_on' => $from->toDateString(), 'ends_on' => $until->toDateString(), 'reason' => $reason,
                'set_by_id' => $by->id, 'set_by_name' => $by->name,
            ]);
        });

        $period->tell('set', $by);
        if ($period->isCurrent()) {
            $period->open(tell: false);
        }

        return $period;
    }

    /** @throws ValidationException */
    private static function check(User $approver, User $standIn, CarbonInterface $from, CarbonInterface $until): void
    {
        $fail = fn (string $field, string $why) => throw ValidationException::withMessages([$field => $why]);

        if ($from->lt(today())) {
            $fail('dates', 'Pick today or a later day.');
        }
        if ($until->lt($from)) {
            $fail('dates', "The last day can't be before the first.");
        }
        if ($until->gt($from->copy()->addDays(self::MAX_DAYS))) {
            $fail('dates', 'From the first day to the last is at most '.self::MAX_DAYS.' days.');
        }
        if (self::stepsOf($approver)->isEmpty()) {
            $fail('standIn', "{$approver->name} approves no step now, so there is nothing to stand in for.");
        }

        $overlapping = fn (User $away): ?self => static::notOver()->where('approver_id', $away->id)
            ->whereDate('starts_on', '<=', $until)->whereDate('ends_on', '>=', $from)->orderBy('starts_on')->first();

        if ($taken = $overlapping($approver)) {
            $fail('dates', "{$taken->stand_in_name} already stands in from {$taken->dates()}. Pick other dates, or end that period first.");
        }
        if ($problem = self::problemFor($approver, $standIn, self::modulesOf($approver), $until)) {
            $fail('standIn', $problem);
        }
        if ($away = $overlapping($standIn)) {
            $fail('standIn', "{$standIn->name} is away too, from {$away->dates()}. Pick someone else.");
        }
    }

    /**
     * Ended by $by, before its last day: the steps are the approver's alone again. Before its first day, it is
     * cancelled. Everyone it concerns is told.
     */
    public function end(User $by): void
    {
        $ended = static::whereKey($this->id)->notOver()->get()->each(fn (self $period) => $period->update([
            'ended_at' => now(), 'ended_by_id' => $by->id, 'ended_by_name' => $by->name,
        ]))->isNotEmpty();
        $this->refresh();

        if ($ended) {
            $this->tell('ended', $by);
            $this->close();
        }
    }

    /**
     * It has started: its stand-in is told ($tell, when it was set for later) and sent each request waiting at the
     * approver's steps. Once (opened_at).
     */
    public function open(bool $tell = true): void
    {
        ActivityLog::withoutRecording(fn () => $this->update(['opened_at' => now()]));

        $waiting = ApprovalRequest::waitingForDecisionBy($this->standIn)->with(ApprovalRequest::withDetails())->oldest('requested_at')->get()
            ->filter(fn (ApprovalRequest $request) => $request->currentStep()?->flowStep?->approver_id === $this->approver_id);

        if ($tell) {
            $this->standIn->notify(new StandInNotice($this, 'started', $waiting->count()));
        }
        $waiting->each(fn (ApprovalRequest $request) => $this->standIn->notify(new ApprovalRequested($request, $request->currentStep(), $this->approver)));
    }

    /** It is over: what its stand-in was sent for the approver no longer waits in their unread list. Once (closed_at). */
    public function close(): void
    {
        $this->standIn->unreadNotifications()->where('type', ApprovalRequested::class)
            ->where('data->stand_in_for_id', $this->approver_id)->update(['read_at' => now()]);

        ActivityLog::withoutRecording(fn () => $this->update(['closed_at' => now()]));
    }

    /**
     * Tells everyone it concerns but $by, who set or ended it: the stand-in, the approver, and when the approver did it
     * themselves, Super Admins.
     */
    private function tell(string $event, User $by): void
    {
        $people = collect([$this->standIn, $this->approver]);
        if ($by->is($this->approver)) {
            $people = $people->concat(User::active()->where('role', User::ROLE_SUPER_ADMIN)->get());
        }

        Notification::send($people->reject(fn (User $user) => $user->is($by) || $user->isDeactivated())->unique('id'), new StandInNotice($this, $event));
    }
}
