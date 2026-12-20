<?php

namespace App\Models;

use App\Notifications\ApprovalDecided;
use App\Notifications\ApprovalRequested;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;

/**
 * A request from staff for the CEO's approval. Only users ranked CEO (User::isCeo) decide it, and each of them is
 * notified; the first to approve or reject decides. Management and Super Admin see every request too. The staff
 * member who asked is then notified and carries
 * on with the next step, if any: print the Immigration letter, or hand over the transferred workers. A special pass
 * needs none: the CEO's approval issues the passes.
 */
class ApprovalRequest extends Model
{
    protected $guarded = [];

    /** What staff send for approval, keyed by the subject's morph alias (see AppServiceProvider). */
    public const TYPES = [
        'leave' => ['label' => 'Leave application', 'icon' => 'calendar', 'module' => 'labour', 'next' => 'Print the letter for Immigration.'],
        'special_pass' => ['label' => 'Special pass', 'icon' => 'id-card', 'module' => 'contractor'],
        'local_transfer' => ['label' => 'Local transfer', 'icon' => 'handshake', 'module' => 'local-transfer', 'next' => 'Hand over the workers.'],
        'vdr_batch' => ['label' => 'VDR batch', 'icon' => 'id-card-lanyard', 'module' => 'vdr', 'next' => 'Submit the batch to FWCMS.'],
        'permit_renewal' => ['label' => 'PLKS renewal', 'icon' => 'repeat-2', 'module' => 'renewal', 'next' => 'Submit the renewal to JIM.'],
        'outsource_renewal' => ['label' => 'Outsource renewal', 'icon' => 'repeat-2', 'module' => 'renewal', 'next' => 'Submit the renewal on FWCMS.'],
        'payment_request' => ['label' => 'Payment request', 'icon' => 'banknote', 'module' => 'renewal', 'next' => 'Finance pay it by FPX on FWCMS.'],
    ];

    public const STATUSES = [
        'pending' => ['label' => 'Pending', 'color' => 'amber'],
        'approved' => ['label' => 'Approved', 'color' => 'green'],
        'rejected' => ['label' => 'Rejected', 'color' => 'red'],
        'withdrawn' => ['label' => 'Withdrawn', 'color' => 'zinc'],
    ];

    protected function casts(): array
    {
        return ['requested_at' => 'datetime', 'decided_at' => 'datetime'];
    }

    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /** The subject with what its summary and details need. */
    public static function withDetails(): array
    {
        return ['requester', 'decider', 'subject' => fn (MorphTo $morph) => $morph->morphWith([
            LeaveApplication::class => ['worker', 'contractor'],
            SpecialPassApplication::class => ['contractor', 'passes'],
            LocalTransfer::class => ['fromContractor', 'toContractor', 'workers'],
            VdrBatch::class => ['workorder.contractor', 'workorder.quota', 'workers', 'approvalSteps'],
            PermitRenewal::class => ['contractor', 'workers', 'approvalSteps'],
            OutsourceRenewal::class => ['workers.contractor', 'approvalSteps'],
            PaymentRequest::class => ['renewal', 'workers.contractor', 'approvalSteps'],
        ])];
    }

    /** By reference no., worker, contractor or the staff member who asked. */
    public function scopeSearch(Builder $query, string $term): Builder
    {
        $like = '%'.trim($term).'%';
        $named = fn ($q) => $q->where('name', 'like', $like);

        return $query->where(fn ($q) => $q
            ->whereHas('requester', $named)
            ->orWhereHasMorph('subject', [LeaveApplication::class], fn ($s) => $s->where('reference_no', 'like', $like)
                ->orWhereHas('worker', fn ($w) => $w->where('name', 'like', $like)->orWhere('passport_no', 'like', $like))
                ->orWhereHas('contractor', $named))
            ->orWhereHasMorph('subject', [SpecialPassApplication::class], fn ($s) => $s->where('reference_no', 'like', $like)
                ->orWhereHas('contractor', $named))
            ->orWhereHasMorph('subject', [LocalTransfer::class], fn ($s) => $s->where('reference_no', 'like', $like)
                ->orWhereHas('fromContractor', $named)->orWhereHas('toContractor', $named))
            ->orWhereHasMorph('subject', [VdrBatch::class], fn ($s) => $s->where('batch_no', 'like', $like)
                ->orWhereHas('workorder', fn ($w) => $w->where('workorder_no', 'like', $like)->orWhereHas('contractor', $named)))
            ->orWhereHasMorph('subject', [PermitRenewal::class], fn ($s) => $s->where('workorder_no', 'like', $like)
                ->orWhereHas('contractor', $named))
            ->orWhereHasMorph('subject', [OutsourceRenewal::class], fn ($s) => $s->where('workorder_no', 'like', $like)
                ->orWhere('nationality', 'like', $like))
            ->orWhereHasMorph('subject', [PaymentRequest::class], fn ($s) => $s->where('reference_no', 'like', $like)
                ->orWhereHas('renewal', fn ($r) => $r->where('workorder_no', 'like', $like))));
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->subject_type]['label'] ?? 'Request';
    }

    public function icon(): string
    {
        return self::TYPES[$this->subject_type]['icon'] ?? 'clipboard-check';
    }

    /** The module the application belongs to (User::MODULES): its record opens for those who open it. */
    public function module(): ?string
    {
        return self::TYPES[$this->subject_type]['module'] ?? null;
    }

    /** Said once it is approved: the step staff take next, or for a special pass, that its passes are issued. */
    public function approvedNote(): string
    {
        return $this->subject_type === 'special_pass'
            ? 'The passes are issued, valid for '.SpecialPassApplication::VALID_DAYS.' days.'
            : 'Next: '.lcfirst($this->nextStep());
    }

    public function nextStep(): string
    {
        // Outsourced workers go on a contract, generated before the handover.
        if ($this->subject_type === 'local_transfer' && $this->subject?->isOutsource() && ! $this->subject->hasContract()) {
            return 'Generate the contract, then hand over the workers.';
        }

        return self::TYPES[$this->subject_type]['next'] ?? '';
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status]['label'];
    }

    public function statusColor(): string
    {
        return self::STATUSES[$this->status]['color'];
    }

    public function reference(): string
    {
        return $this->subject?->reference_no ?? '—';
    }

    /** "Leave application LV-2612-00003". */
    public function title(): string
    {
        return $this->typeLabel().' '.$this->reference();
    }

    /** One line about what is being approved. */
    public function summary(): string
    {
        $s = $this->subject;

        return match ($this->subject_type) {
            'leave' => "{$s->worker->name}, {$s->days()} days in {$s->destination} from {$s->leave_from->format('d M Y')}",
            'special_pass' => "{$s->contractor->name}, {$s->passes->count()} ".str('worker')->plural($s->passes->count()).": {$s->reason}",
            'local_transfer' => "{$s->workers_count} ".($s->isOutsource() ? 'outsource ' : '').str('worker')->plural($s->workers_count)." from {$s->fromContractor->name} to {$s->toContractor->name}",
            'vdr_batch' => "{$s->workers->count()} new ".($s->workorder->isOutsource() ? 'outsource ' : '').str('worker')->plural($s->workers->count())." from {$s->country} for {$s->workorder->contractor->name}, workorder {$s->workorder->workorder_no}",
            'permit_renewal' => "{$s->workers->count()} work ".str('permit')->plural($s->workers->count())." to renew for {$s->contractor->name}, workorder {$s->workorder_no}",
            'outsource_renewal' => "{$s->workers->whereNull('outcome')->count()} outsource work ".str('permit')->plural($s->workers->whereNull('outcome')->count())." to renew, {$s->nationality}, {$s->batchLabel()}, workorder {$s->workorder_no}",
            'payment_request' => "{$s->purposeLabel()} payment of {$s->amountLabel()} for {$s->workers_count} outsource ".str('worker')->plural($s->workers_count).", outsource renewal {$s->renewal->workorder_no}",
            default => '',
        };
    }

    /**
     * The summary in two short lines for the list: who it is about, then the facts, without the words the
     * Request column already says ("to renew", "new"). The sentence (summary()) stays for emails and search.
     *
     * @return array{who: string, what: string}
     */
    public function brief(): array
    {
        $s = $this->subject;
        $workers = fn (int $count, string $kind = ''): string => $count.' '.($kind ? "{$kind} " : '').str('worker')->plural($count);

        [$who, $facts] = match ($this->subject_type) {
            'leave' => [$s->worker->name, ["{$s->days()} days", $s->destination, 'from '.$s->leave_from->format('d M Y')]],
            'special_pass' => [$s->contractor->name, [$workers($s->passes->count()), $s->reason]],
            'local_transfer' => ["{$s->fromContractor->name} → {$s->toContractor->name}", [$workers($s->workers_count, $s->isOutsource() ? 'outsource' : '')]],
            'vdr_batch' => [$s->workorder->contractor->name, [$workers($s->workers->count(), $s->workorder->isOutsource() ? 'outsource' : ''), $s->country, "WO {$s->workorder->workorder_no}"]],
            // Its reference is the workorder number, already in the Reference column
            'permit_renewal' => [$s->contractor->name, [$s->workers->count().' '.str('permit')->plural($s->workers->count()), $s->isSpecialPass() ? 'Special Pass' : null]],
            'outsource_renewal' => ['Outsource · '.$s->nationality, [$s->workers->whereNull('outcome')->count().' '.str('permit')->plural($s->workers->whereNull('outcome')->count()), $s->batchLabel()]],
            'payment_request' => ["{$s->purposeLabel()} · {$s->amountLabel()}", [$workers($s->workers_count, 'outsource'), "WO {$s->renewal->workorder_no}"]],
            default => ['', []],
        };

        return ['who' => $who, 'what' => implode(' · ', array_filter($facts))];
    }

    /** Where staff carry on once it is decided. */
    public function recordUrl(): ?string
    {
        $s = $this->subject;

        return match ($this->subject_type) {
            'leave' => route('labour.leave', ['view' => $s->id]),
            'special_pass' => route('contractors.show', ['contractor' => $s->contractor_id, 'tab' => 'special-pass', 'application' => $s->id]),
            'local_transfer' => route('local-transfers.show', $s),
            'vdr_batch' => route('vdr.batches.show', $s),
            'permit_renewal' => route('renewals.show', $s),
            'outsource_renewal' => route('outsource-renewals.show', $s),
            'payment_request' => route('outsource-renewals.show', ['renewal' => $s->outsource_renewal_id, 'tab' => 'payments']),
            default => null,
        };
    }

    /**
     * Why it can't be approved as it stands, or null. Leave is checked again (the permit or passport may have
     * changed), and so is a transfer's receiving contractor (it may no longer be active).
     */
    public function problem(): ?string
    {
        $s = $this->subject;

        return match ($this->subject_type) {
            'leave' => $s->status !== 'pending'
                ? 'The application is no longer pending.'
                : LeaveApplication::problemFor($s->worker, $s->leave_from, $s->return_by, $s->id),
            'special_pass' => $s->cancelled ? 'The application was withdrawn.' : null,
            'local_transfer' => $s->status !== 'requested' || $s->approval_step !== 'ceo_approved'
                ? "The transfer is no longer waiting for the CEO's approval."
                : LocalTransfer::contractorProblem($s->fromContractor, $s->toContractor),
            'vdr_batch' => match (true) {
                ! $s->isInApproval() || $s->approval_step !== 'ceo_approved' => "The batch is no longer waiting for the CEO's approval.",
                (bool) $s->workorder->quota?->isExpired() => 'The quota approval expired on '.$s->workorder->quota->expires_at->format('d M Y').'.',
                default => null,
            },
            'permit_renewal', 'outsource_renewal' => ! $s->isInApproval() || $s->approval_step !== 'ceo_approved'
                ? "The renewal is no longer waiting for the CEO's approval."
                : null,
            'payment_request' => match (true) {
                ! $s->isInApproval() || $s->approval_step !== 'ceo_approved' => "The payment request is no longer waiting for the CEO's approval.",
                (float) $s->total_amount > PaymentRequest::LIMIT => 'One payment request is at most RM '.number_format(PaymentRequest::LIMIT).'.',
                default => null,
            },
            default => null,
        };
    }

    /** Users ranked CEO decide pending requests, never their own. */
    public function canBeDecidedBy(User $user): bool
    {
        return $this->status === 'pending' && $user->isCeo() && $this->requested_by !== $user->id;
    }

    /** Whoever asked, the CEO, Management and Super Admin can see the request. */
    public function isVisibleTo(User $user): bool
    {
        return $this->requested_by === $user->id || self::seesEveryRequest($user);
    }

    /** The CEO decides them; Management and Super Admin follow them. Staff see only their own. */
    public static function seesEveryRequest(User $user): bool
    {
        return $user->isCeo() || Gate::forUser($user)->allows('management');
    }

    /** Send $subject to the CEO. */
    public static function submit(Model $subject, User $by): self
    {
        $request = static::create([
            'subject_type' => $subject->getMorphClass(),
            'subject_id' => $subject->getKey(),
            'requested_by' => $by->id,
            'requested_at' => now(),
            'status' => 'pending',
        ]);

        Notification::send(User::approvers()->whereKeyNot($by->id)->get(), new ApprovalRequested($request));

        return $request;
    }

    public function approve(User $by, ?string $note = null): void
    {
        $this->decide($by, 'approved', $note);
    }

    public function reject(User $by, string $note): void
    {
        $this->decide($by, 'rejected', $note);
    }

    /** Staff cancelled what they asked for before it was decided. */
    public function withdraw(): void
    {
        if ($this->status === 'pending') {
            $this->update(['status' => 'withdrawn', 'decided_at' => now()]);
            $this->closeRequestNotifications();
        }
    }

    private function decide(User $by, string $status, ?string $note): void
    {
        abort_unless($this->canBeDecidedBy($by), 403);
        $note = trim((string) $note) ?: null;

        DB::transaction(function () use ($by, $status, $note) {
            match ($this->subject_type) {
                'leave' => $this->subject->update(['status' => $status, 'decided_by' => $by->name, 'decided_at' => now(), 'decision_note' => $note]),
                // Approved in SKIM: the passes are issued at once, valid from today
                'special_pass' => $status === 'approved' ? $this->subject->approve() : $this->subject->update(['approval_status' => $status]),
                'local_transfer', 'vdr_batch', 'permit_renewal', 'outsource_renewal', 'payment_request' => $this->subject->ceoDecided($by, $status, $note),
            };
            $this->update(['status' => $status, 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => $note]);

            // Leave approved once it has already started: the worker is away from now, not from tonight
            if ($this->subject_type === 'leave' && $status === 'approved') {
                $this->subject->markAway();
            }
        });

        $this->closeRequestNotifications();
        $this->requester->notify(new ApprovalDecided($this->fresh(self::withDetails())));
    }

    /** Once decided or withdrawn, the request no longer waits in anyone's unread list. */
    private function closeRequestNotifications(): void
    {
        DatabaseNotification::query()
            ->where('type', ApprovalRequested::class)
            ->whereNull('read_at')
            ->where('data->approval_request_id', $this->id)
            ->update(['read_at' => now()]);
    }
}
