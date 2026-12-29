<?php

namespace App\Models;

use App\Models\Concerns\GoesForApproval;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A worker's application for leave to return to their home country. Staff submit it, which sends it through the Leave
 * approval steps (Configuration > Approval Steps: the CEO's, as it starts), each decided in Notifications. Returned for
 * correction, or taken back by whoever sent it, it is a draft: only then can it be edited, and it is sent again from
 * there. It keeps the worker's dates meanwhile. Once approved, CLAB issues a letter for Immigration (Jabatan Imigresen
 * Malaysia).
 */
class LeaveApplication extends Model
{
    use GoesForApproval;

    protected $guarded = [];

    /** The worker's substatus while away on approved leave (markAway); Configuration counts it as Inactive. */
    public const AWAY_SUBSTATUS = 'Leave With Notice';

    /** Leave rules confirmed by CLAB (6 Dec 2026); maximum raised from 30 to 60 days. Reasons: Configuration > Labour > Leave reasons. */
    public const MAX_DAYS = 60;

    /**
     * How the worker leaves Malaysia, and the exit points (airports, ferry terminals, land checkpoints)
     * in Peninsular Malaysia for each. Any terminal may be used (confirmed by CLAB, 6 Dec 2026).
     */
    public const TRANSPORTS = [
        'flight' => ['label' => 'Flight', 'exit_points' => [
            'Kuala Lumpur International Airport, Terminal 1',
            'Kuala Lumpur International Airport, Terminal 2',
            'Penang International Airport',
            'Senai International Airport, Johor',
            'Langkawi International Airport',
            'Sultan Abdul Aziz Shah Airport, Subang',
        ]],
        'ferry' => ['label' => 'Ferry', 'exit_points' => [
            'Port Klang Ferry Terminal',
            'Melaka International Ferry Terminal',
            'Stulang Laut Ferry Terminal, Johor Bahru',
            'Puteri Harbour International Ferry Terminal, Johor',
            'Pasir Gudang Ferry Terminal',
        ]],
        'land' => ['label' => 'Land', 'exit_points' => [
            'Sultan Iskandar Building CIQ, Johor Bahru',
            'Sultan Abu Bakar CIQ, Tanjung Kupang',
            'Bukit Kayu Hitam, Kedah',
            'Padang Besar, Perlis',
            'Rantau Panjang, Kelantan',
            'Pengkalan Hulu, Perak',
        ]],
    ];

    /** Not rejected or cancelled: the worker's dates are taken. */
    public const HOLDING = ['draft', 'pending', 'approved'];

    /** Shown status: stored status plus where an approved leave is in time. A draft was returned, or taken back. */
    public const STATUSES = [
        'draft' => ['label' => 'Draft', 'color' => 'zinc'],
        'pending' => ['label' => 'Pending approval', 'color' => 'amber'],
        'approved' => ['label' => 'Approved', 'color' => 'blue'],
        'on_leave' => ['label' => 'On leave', 'color' => 'teal'],
        'overdue' => ['label' => 'Not returned', 'color' => 'red'],
        'returned' => ['label' => 'Returned', 'color' => 'green'],
        'rejected' => ['label' => 'Rejected', 'color' => 'zinc'],
        'cancelled' => ['label' => 'Cancelled', 'color' => 'zinc'],
    ];

    protected function casts(): array
    {
        return [
            'leave_from' => 'date',
            'return_by' => 'date',
            'returned_at' => 'date',
            'applied_at' => 'datetime',
            'decided_at' => 'datetime',
            'worker_away_at' => 'datetime',
        ];
    }

    public function transportLabel(): ?string
    {
        return self::TRANSPORTS[$this->transport]['label'] ?? null;
    }

    /** The only time it can be edited: while it waits, its approvers go by what it says; once approved, the letter does. */
    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }

    /** Leave that hasn't started can still be cancelled. */
    public function canCancel(): bool
    {
        return in_array($this->status(), self::HOLDING, true);
    }

    /** The worker has left (or should be back): CLAB records the return. */
    public function canMarkReturned(): bool
    {
        return in_array($this->status(), ['on_leave', 'overdue'], true);
    }

    /**
     * The leave has started: the worker's substatus becomes AWAY_SUBSTATUS, keeping the one they had to put back when
     * they return (markBack). Once per leave, while it's on (from the leave date to the return date, not back yet), and
     * only for a worker still active. Their outsource contract carries on. Run nightly (skim:mark-workers-on-leave), as
     * SKIM's doing, and when leave that has already started is approved, as the doing of $by who approved it. True when
     * the worker was marked away.
     */
    public function markAway(?User $by = null): bool
    {
        $worker = $this->worker;

        if ($this->worker_away_at || $this->status() !== 'on_leave' || $worker->status !== 'active') {
            return false;
        }

        $markAway = fn () => DB::transaction(function () use ($worker, $by) {
            $this->update(['worker_away_at' => now(), 'worker_substatus_before' => $worker->substatus]);
            $worker->changeSubstatus(
                self::AWAY_SUBSTATUS,
                "On leave {$this->reference_no}, {$this->leave_from->format('d M Y')} to {$this->return_by->format('d M Y')}.",
                $by?->name ?? ActivityLog::SKIM,
                keepContract: true,
            );
        });

        $by ? $markAway() : ActivityLog::asSkim($markAway);

        return true;
    }

    /**
     * Back from leave: the substatus the worker had before markAway, unless staff have changed it since. One who came
     * back through VDR, on a new record, leaves this one as it is.
     *
     * @return ?string where they are on that new one (Worker::cameBackTo())
     */
    public function markBack(string $by): ?string
    {
        $worker = $this->worker;
        if (! $this->worker_away_at || $worker->substatus !== self::AWAY_SUBSTATUS) {
            return null;
        }

        if (($now = $worker->cameBackTo()) === null) {
            $worker->changeSubstatus((string) $this->worker_substatus_before, "Back from leave {$this->reference_no}.", $by);
        }

        return $now;
    }

    public function hasLetter(): bool
    {
        return in_array($this->status(), ['approved', 'on_leave', 'overdue', 'returned'], true);
    }

    /** Checked before each step's approval: still pending, and the leave rules still met (the permit or passport may have changed). */
    public function approvalCheck(): ?string
    {
        return $this->status !== 'pending'
            ? 'The application is no longer pending.'
            : self::problemFor($this->worker, $this->leave_from, $this->return_by, $this->id);
    }

    /** Approved: the letter can be printed. Leave that has already started marks the worker away now, by $by. */
    public function approvedByAll(User $by, ?string $note): void
    {
        $this->update(['status' => 'approved', 'decided_by' => $by->name, 'decided_at' => now(), 'decision_note' => $note]);
        $this->markAway($by);
    }

    public function rejectedInApproval(User $by, string $note): void
    {
        $this->update(['status' => 'rejected', 'decided_by' => $by->name, 'decided_at' => now(), 'decision_note' => $note]);
    }

    public function backToDraft(): void
    {
        $this->update(['status' => 'draft']);
    }

    /**
     * A draft put right, with $changes, and sent for approval again by $by, from the first step. False if it is no
     * longer a draft (sent or cancelled meanwhile by someone else).
     *
     * @param  array<string, mixed>  $changes
     */
    public function sendAgain(User $by, array $changes): bool
    {
        $sent = ApprovalRequest::locking($this, function (self $leave) use ($by, $changes): bool {
            if (! $leave->isDraft()) {
                return false;
            }
            $leave->update($changes + ['status' => 'pending']);
            ApprovalRequest::send($leave, $by);

            return true;
        });
        $this->refresh();

        return $sent;
    }

    public function worker(): BelongsTo
    {
        return $this->belongsTo(Worker::class);
    }

    public function contractor(): BelongsTo
    {
        return $this->belongsTo(Contractor::class)->withoutGlobalScope(Contractor::NOT_CLAB);
    }

    public function status(): string
    {
        if ($this->status !== 'approved') {
            return $this->status;
        }

        return match (true) {
            $this->returned_at !== null => 'returned',
            $this->return_by->lt(today()) => 'overdue',
            $this->leave_from->lte(today()) => 'on_leave',
            default => 'approved',
        };
    }

    /**
     * How many applications show each status (see status()), worked out in the database.
     *
     * @return array<string, int>
     */
    public static function countsByShownStatus(): array
    {
        $shown = "case when status <> 'approved' then status when returned_at is not null then 'returned'"
            ." when return_by < ? then 'overdue' when leave_from <= ? then 'on_leave' else 'approved' end";

        return static::query()->toBase()
            ->selectRaw($shown.' as shown, count(*) as total', [today(), today()])
            ->groupBy('shown')
            ->pluck('total', 'shown')
            ->map(fn ($total) => (int) $total)
            ->all();
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status()]['label'];
    }

    public function statusColor(): string
    {
        return self::STATUSES[$this->status()]['color'];
    }

    public function days(): int
    {
        return (int) $this->leave_from->diffInDays($this->return_by) + 1;
    }

    /** LV-2612-00001, given when the application is made; the Immigration letter uses it too. */
    public function assignReferenceNo(?Carbon $on = null): void
    {
        $prefix = 'LV-'.($on ?? now())->format('ym').'-';
        $last = static::where('reference_no', 'like', $prefix.'%')->max('reference_no');
        $next = $last ? (int) substr($last, -5) + 1 : 1;

        $this->update(['reference_no' => $prefix.str_pad((string) $next, 5, '0', STR_PAD_LEFT)]);
    }

    /**
     * Why $worker can't take leave from $from to $returnBy, or null when it can.
     * The worker must be active, the leave at most MAX_DAYS, the permit and passport valid until the
     * return date (to re-enter Malaysia), and no other leave of theirs, a draft too, may overlap.
     */
    public static function problemFor(Worker $worker, Carbon $from, Carbon $returnBy, ?int $ignoreId = null): ?string
    {
        $days = (int) $from->diffInDays($returnBy) + 1;

        return match (true) {
            $worker->status !== 'active' => "The worker is not active ({$worker->substatusLabel()}).",
            $returnBy->lt($from) => 'The return date must be on or after the leave date.',
            $days > self::MAX_DAYS => 'Leave can be at most '.self::MAX_DAYS." days (this is {$days}).",
            ! $worker->permit_expires_at || $worker->permit_expires_at->lt($returnBy) => 'The work permit expires on '.($worker->permit_expires_at?->format('d M Y') ?? '—').', before the return date. Renew it first.',
            ! $worker->passport_expires_at || $worker->passport_expires_at->lt($returnBy) => 'The passport expires on '.($worker->passport_expires_at?->format('d M Y') ?? '—').', before the return date.',
            static::where('worker_id', $worker->id)->whereIn('status', self::HOLDING)->whereNull('returned_at')
                ->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))
                ->whereDate('leave_from', '<=', $returnBy)->whereDate('return_by', '>=', $from)->exists() => 'The worker already has a leave application for these dates.',
            default => null,
        };
    }

    /**
     * Applications showing $status (see STATUSES and status()): approved leave shows as approved, on leave, not
     * returned or returned depending on today. Shared by the leave list's status filter and the Labour dashboard.
     */
    public function scopeShowingStatus(Builder $query, string $status): Builder
    {
        $notBack = fn () => $query->where('leave_applications.status', 'approved')->whereNull('leave_applications.returned_at');

        return match ($status) {
            'approved' => $notBack()->where('leave_applications.leave_from', '>', today()),
            'on_leave' => $notBack()->where('leave_applications.leave_from', '<=', today())->where('leave_applications.return_by', '>=', today()),
            'overdue' => $query->notReturned(),
            'returned' => $query->where('leave_applications.status', 'approved')->whereNotNull('leave_applications.returned_at'),
            default => $query->where('leave_applications.status', $status),
        };
    }

    /**
     * Approved leave whose return date has passed with no return recorded: the worker is not back.
     * Shared by the leave list ("overdue"), the daily alert and the badge on the Home box.
     */
    public function scopeNotReturned(Builder $query): Builder
    {
        return $query->where('leave_applications.status', 'approved')
            ->whereNull('leave_applications.returned_at')
            ->where('leave_applications.return_by', '<', today());
    }
}
