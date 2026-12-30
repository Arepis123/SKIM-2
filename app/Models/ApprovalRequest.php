<?php

namespace App\Models;

use App\Notifications\ApprovalDecided;
use App\Notifications\ApprovalRequested;
use App\Notifications\StepDecidedForYou;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;

/**
 * A request for approval of an application (GoesForApproval), one per round.
 *
 * It is sent with send(): its kind's steps (ApprovalFlow, Configuration > Approval Steps) are copied into the round
 * (steps(), ApprovalRequestStep) and decided one after the other in Notifications, each by its approver (read live), by
 * whoever stands in for them while they are away (ApprovalDelegation), or by any Super Admin for them, the first
 * decision counting. Pending while open; approved once its last step is, or rejected at any step (canBeRejected). It may
 * also be returned for correction at any step, or taken back by whoever sent it (takeBack, but for payment requests),
 * which makes the application a draft: sending it again is a new request, for a new round from the first step. Who
 * decided each step, for whom and as what is kept on the step.
 *
 * Its approvers are notified as it reaches them, and see it from then; whoever asked sees where it waits ("Pending HOU
 * Operation"), and anyone who decided a step their own part ("Verified by you"), until it is decided (statusFor). The
 * staff member who asked is then notified and carries on with the next step, if any: print the Immigration letter, or
 * hand over the transferred workers. A special pass needs none: its approval issues the passes.
 *
 * Who asked and who decided are kept by name as they were then (requested_by_name, decided_by_name), so renaming them
 * later changes no past request; the ids stay for what each of them may see and do.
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
        'permit_renewal' => ['label' => 'PLKS renewal', 'icon' => 'repeat-2', 'module' => 'renewal', 'next' => 'Submit the renewal to FWCMS/JIM.'],
        'outsource_renewal' => ['label' => 'Outsource renewal', 'icon' => 'repeat-2', 'module' => 'renewal', 'next' => 'Submit the renewal to FWCMS/JIM.'],
        'payment_request' => ['label' => 'Payment request', 'icon' => 'banknote', 'module' => 'renewal', 'next' => 'Finance pay it.'],
    ];

    /** Anyone but whoever decides it sees, in place of pending, where it waits or their own part (statusFor). */
    public const STATUSES = [
        'pending' => ['label' => 'Pending', 'color' => 'amber'],
        'approved' => ['label' => 'Approved', 'color' => 'green'],
        'rejected' => ['label' => 'Rejected', 'color' => 'red'],
        'returned' => ['label' => 'Returned', 'color' => 'orange'],
        'withdrawn' => ['label' => 'Withdrawn', 'color' => 'zinc'],
        'taken_back' => ['label' => 'Taken back', 'color' => 'zinc'],
    ];

    /** Ended by whoever asked, not by a decision: cancelled, or taken back to put it right. */
    public const NOT_DECIDED = ['withdrawn', 'taken_back'];

    /** Not decided yet. */
    public const OPEN = ['pending'];

    /** Its steps, with who may decide each now: its approver, and whoever stands in for them. */
    public const WITH_APPROVERS = ['steps.flowStep.flow', 'steps.flowStep.approver.awayNow.standIn'];

    /** What each kind of application needs loaded for its summary and details. */
    public const SUBJECT_DETAILS = [
        LeaveApplication::class => ['worker', 'contractor'],
        SpecialPassApplication::class => ['contractor', 'passes'],
        LocalTransfer::class => ['fromContractor', 'toContractor', 'workers'],
        VdrBatch::class => ['workorder.contractor', 'workorder.quota', 'workers'],
        PermitRenewal::class => ['contractor', 'workers'],
        OutsourceRenewal::class => ['workers.contractor'],
        PaymentRequest::class => ['renewal', 'contractor', 'lines.contractor', 'lines.permitRenewalWorker.renewal.contractor', 'lines.outsourceRenewalWorker.contractor', 'lines.outsourceRenewalWorker.labourWorker.contractor', 'lines.greenCardReplacement.contractor', 'lines.vdrBatchWorker.batch.workorder.contractor'],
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

    /** @return HasMany<ApprovalRequestStep, $this> its round's steps, in order */
    public function steps(): HasMany
    {
        return $this->hasMany(ApprovalRequestStep::class)->orderBy('sort')->orderBy('id');
    }

    /** The step it waits at, while it is open: reached and not decided. */
    public function currentStep(): ?ApprovalRequestStep
    {
        return in_array($this->status, self::OPEN, true) ? $this->steps->first(fn (ApprovalRequestStep $step) => $step->isWaiting()) : null;
    }

    /** The subject with what its summary and details need. */
    public static function withDetails(): array
    {
        return ['requester', ...self::WITH_APPROVERS, 'subject' => fn (MorphTo $morph) => $morph->morphWith(self::SUBJECT_DETAILS)];
    }

    /** Open requests waiting at a step (reached, not decided). */
    public function scopeAtAStep(Builder $query): Builder
    {
        return $query->whereIn($query->qualifyColumn('status'), self::OPEN)
            ->whereHas('steps', fn (Builder $step) => $step->whereNotNull('reached_at')->whereNull('outcome'));
    }

    /**
     * What waits for $user's decision: a request waiting at a step they approve (in a kind they may approve now:
     * User::approvalProblem), or at one of an approver they stand in for today. A Super Admin may decide any step, but
     * only their own steps wait for them.
     */
    public function scopeWaitingForDecisionBy(Builder $query, User $user): Builder
    {
        $own = array_filter(array_keys(ApprovalFlow::TYPES), fn (string $type) => $user->approvalProblem($user->isCeo() ? null : ApprovalFlow::TYPES[$type]['module']) === null);

        return $query->where(fn (Builder $q) => $q
            ->where(fn (Builder $q) => $q->atAStepOf($user->id, $own))
            ->orWhere(fn (Builder $q) => $q->waitingForStandIn($user)));
    }

    /** What $user may decide today as someone's stand-in: what waits at the steps of each approver they stand in for. */
    public function scopeWaitingForStandIn(Builder $query, User $user): Builder
    {
        $periods = ApprovalDelegation::current()->with('approver')->where('stand_in_id', $user->id)->get()->each->setRelation('standIn', $user);

        return $query->where(function (Builder $q) use ($periods) {
            $q->whereRaw('1 = 0');
            foreach ($periods as $period) {
                $types = array_filter(array_keys(ApprovalFlow::TYPES), fn (string $type) => $period->coversType($type));
                $q->orWhere(fn (Builder $q) => $q->atAStepOf($period->approver_id, $types));
            }
        });
    }

    /**
     * Open requests of $types waiting at a step whose approver is the user $approverId.
     *
     * @param  array<int, string>  $types  ApprovalFlow::TYPES keys
     */
    public function scopeAtAStepOf(Builder $query, int $approverId, array $types): Builder
    {
        return $query->whereIn('flow_type', array_values($types))->whereIn('status', self::OPEN)
            ->whereHas('steps', fn (Builder $step) => $step->whereNotNull('reached_at')->whereNull('outcome')
                ->whereHas('flowStep', fn (Builder $setup) => $setup->where('approver_id', $approverId)));
    }

    /** What $user may decide (canBeDecidedBy): what waits for them, and for a Super Admin any request waiting at a step. */
    public function scopeDecidableBy(Builder $query, User $user): Builder
    {
        return $user->isSuperAdmin() ? $query->atAStep() : $query->waitingForDecisionBy($user);
    }

    /**
     * The requests $user has a hand in: those they asked for, those at a step they approve once it is reached, those
     * waiting for them as someone's stand-in today, and those they decided a step of or had one decided for them; every
     * one for a Super Admin, who may decide any step.
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $query->when(! $user->isSuperAdmin(), fn (Builder $q) => $q->where(fn (Builder $q) => $q
            ->where('requested_by', $user->id)
            ->orWhere(fn (Builder $q) => $q->waitingForStandIn($user))
            ->orWhereHas('steps', fn (Builder $step) => $step->where(fn (Builder $step) => $step
                ->where(fn (Builder $step) => $step->whereNotNull('reached_at')->whereHas('flowStep', fn (Builder $setup) => $setup->where('approver_id', $user->id)))
                ->orWhere('decided_by_id', $user->id)
                ->orWhere('on_behalf_of_id', $user->id)))));
    }

    /** Open requests by when they reached the step they wait at, longest waiting first. */
    public function scopeLongestWaiting(Builder $query): Builder
    {
        return $query->orderBy(ApprovalRequestStep::select('reached_at')->whereColumn('approval_request_id', 'approval_requests.id')
            ->whereNotNull('reached_at')->whereNull('outcome')->orderBy('sort')->limit(1))->orderBy('approval_requests.id');
    }

    /**
     * Returned for correction to $user, who sent them: still drafts to put right and send again, in the modules they may
     * change, longest ago first.
     *
     * @return Collection<int, self>
     */
    public static function returnedTo(User $user): Collection
    {
        // A payment request is Renewal's or VDR's: by the request itself, below
        $types = array_keys(array_filter(self::TYPES, fn (array $type, string $key) => $key === 'payment_request' || $user->canEdit($type['module']), ARRAY_FILTER_USE_BOTH));

        return static::query()->where('requested_by', $user->id)->where('status', 'returned')->whereIn('subject_type', $types)
            ->whereNotExists(fn (QueryBuilder $later) => $later->from('approval_requests as later')
                ->whereColumn('later.subject_type', 'approval_requests.subject_type')->whereColumn('later.subject_id', 'approval_requests.subject_id')
                ->whereColumn('later.round', '>', 'approval_requests.round'))
            ->with(self::withDetails())->orderBy('decided_at')->orderBy('id')->get()
            // Not one cancelled since
            ->filter(fn (self $request) => $request->subject?->isDraft() && $user->canEdit((string) $request->module()))->values();
    }

    /** Not a request: what one for $subject (a TYPES kind) would call it, for one not sent for approval yet. */
    public static function about(Model $subject): self
    {
        return (new self(['subject_type' => $subject->getMorphClass(), 'subject_id' => $subject->getKey()]))->setRelation('subject', $subject);
    }

    /** Who asked, by their name then; their present name only for a request kept before names were stored. */
    public function requesterName(): string
    {
        return $this->requested_by_name ?? $this->requester?->name ?? '—';
    }

    /** By reference no., worker, contractor, or who asked or decided it (by their names then). */
    public function scopeSearch(Builder $query, string $term): Builder
    {
        $like = '%'.trim($term).'%';
        $named = fn ($q) => $q->where('name', 'like', $like);

        return $query->where(fn ($q) => $q
            ->where('requested_by_name', 'like', $like)
            ->orWhere('decided_by_name', 'like', $like)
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
                ->orWhereHas('contractor', $named)->orWhereHas('lines.contractor', $named)
                ->orWhereHas('renewal', fn ($r) => $r->where('workorder_no', 'like', $like))
                ->orWhereHas('lines.permitRenewalWorker.renewal', fn ($r) => $r->where('workorder_no', 'like', $like))
                ->orWhereHas('lines.greenCardReplacement', fn ($r) => $r->where('workorder_no', 'like', $like)->orWhereHas('contractor', $named))
                ->orWhereHas('lines.vdrBatchWorker.batch', fn ($b) => $b->where('batch_no', 'like', $like)
                    ->orWhereHas('workorder', fn ($w) => $w->where('workorder_no', 'like', $like)->orWhereHas('contractor', $named)))));
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->subject_type]['label'] ?? 'Request';
    }

    public function icon(): string
    {
        return self::TYPES[$this->subject_type]['icon'] ?? 'clipboard-check';
    }

    /** The module the application belongs to (User::MODULES): its record opens for those who open it. A payment request's is Renewal or VDR. */
    public function module(): ?string
    {
        if ($this->subject_type === 'payment_request' && $this->subject) {
            return $this->subject->module();
        }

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
        if ($this->subject_type === 'payment_request' && $this->subject) {
            return 'Finance '.lcfirst($this->subject->howToPay()).'.';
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

    /**
     * The status as $user sees it, [label, color]: Pending when it waits for them. Until it is decided, whoever asked
     * sees where it waits ("Pending HOU Operation", "Pending CEO"), anyone who decided a step their own part ("Verified
     * by you"); then the decision, or that it was returned, taken back or withdrawn.
     *
     * @return array{0: string, 1: string}
     */
    public function statusFor(User $user): array
    {
        $step = $this->currentStep();

        return match (true) {
            ! $step => [$this->statusLabel(), $this->statusColor()],
            $step->flowStep?->isDecidableBy($user) => ['Pending', 'amber'],
            // "Verified by you": not "Approved", which is the whole request's
            $this->requested_by !== $user->id && ($part = $this->partOf($user)) !== null => [$part === 'Decided for you' ? $part : "{$part} by you", 'sky'],
            default => [$step->waitingLabel(), 'amber'],
        };
    }

    /**
     * Where one of its steps stands, [label, color], on the application's Approval tab: how it was decided, that it
     * waits, or for one never decided, that the request ended there or before it.
     *
     * @return array{0: string, 1: string}
     */
    public function standingOf(ApprovalRequestStep $step): array
    {
        return match (true) {
            $step->isDecided() => [self::STATUSES[$step->outcome]['label'], self::STATUSES[$step->outcome]['color']],
            $step->isWaiting() && in_array($this->status, self::OPEN, true) => ['Waiting', 'amber'],
            $step->isWaiting() => [$this->statusLabel(), $this->statusColor()],
            default => ['Not reached', 'zinc'],
        };
    }

    /**
     * $user's own part in the request: Requested, if it is theirs; otherwise the last step they decided, said short
     * ("Verified" for "Verified by HOU Operation"), or that one was decided for them. Null: they had no hand in it.
     */
    public function partOf(User $user): ?string
    {
        if ($this->requested_by === $user->id) {
            return 'Requested';
        }

        $decided = $this->steps->filter(fn (ApprovalRequestStep $step) => $step->isDecided() && $step->decided_by_id === $user->id)->last();
        $forThem = $this->steps->first(fn (ApprovalRequestStep $step) => $step->on_behalf_of_id === $user->id);

        return $decided?->outcomeWord() ?? ($forThem ? 'Decided for you' : null);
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
            'payment_request' => "{$s->purposeLabel()} payment of {$s->amountLabel()} for {$s->workersLabel()}, {$s->forLabel()}",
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
            'payment_request' => ["{$s->purposeLabel()} · {$s->amountLabel()}", [$s->workersLabel(), $s->renewal ? "WO {$s->renewal->workorder_no}" : $s->forLabel()]],
            default => ['', []],
        };

        return ['who' => $who, 'what' => implode(' · ', array_filter($facts))];
    }

    /**
     * The request before it for the same application, which it sends again: returned for correction, or taken back.
     * Null for the first round.
     */
    public function previousRound(): ?self
    {
        return $this->round > 1
            ? static::with('steps')->where('subject_type', $this->subject_type)->where('subject_id', $this->subject_id)->where('round', '<', $this->round)->orderByDesc('round')->orderByDesc('id')->first()
            : null;
    }

    /** How it ended, with the reason given: "Returned by Datuk Hamid on 24 Dec 2026: No ticket attached.", or null while it is open. */
    public function endedLine(): ?string
    {
        return $this->decided_at && ! in_array($this->status, self::OPEN, true)
            ? $this->statusLabel().($this->status === 'withdrawn' ? '' : ' by '.$this->deciderLabel()).' on '.$this->decided_at->format('d M Y').($this->decision_note ? ': '.$this->decision_note : '')
            : null;
    }

    /** Where staff carry on once it is decided. */
    public function recordUrl(): ?string
    {
        return $this->subject ? self::pageOf($this->subject) : null;
    }

    /** The page of an application sent for approval (a TYPES kind), or null for any other record. */
    public static function pageOf(Model $s): ?string
    {
        return match ($s->getMorphClass()) {
            'leave' => route('labour.leave', ['view' => $s->id]),
            'special_pass' => route('contractors.show', ['contractor' => $s->contractor_id, 'tab' => 'special-pass', 'application' => $s->id]),
            'local_transfer' => route('local-transfers.show', $s),
            'vdr_batch' => route('vdr.batches.show', $s),
            'permit_renewal' => route('renewals.show', $s),
            'outsource_renewal' => route('outsource-renewals.show', $s),
            'payment_request' => $s->page(),
            default => null,
        };
    }

    /**
     * Everyone with a hand in the request, in order: whoever asked, then each step of its round by who did it, or who
     * approves it now while it is still to be done. role: who the step is done by ("CEO" for "Approved by CEO"). state:
     * done, returned, waiting, upcoming, rejected, withdrawn, taken_back or unreached (a step of one that ended before
     * it). mark: a decision made for the step's approver ("for Datuk Hamid · Stand-in"), one by whoever sent it ("also
     * sent it") or by someone who did an earlier step too ("also did Verified by Finance"), and a step waiting whose
     * approver changed ("approver changed from Lim Siew Peng on 24 Dec 2026") or is away ("or Nor Azman, standing in").
     *
     * @return list<array{name: string, role: string, state: string, at: ?CarbonInterface, note: ?string, mark: ?string}>
     */
    public function chain(): array
    {
        $link = fn (string $name, string $role, string $state, ?CarbonInterface $at = null, ?string $note = null, ?string $mark = null): array => compact('name', 'role', 'state', 'at', 'note', 'mark');
        $open = in_array($this->status, self::OPEN, true);
        $chain = [$link($this->requesterName(), 'Requester', 'done', $this->requested_at)];
        $decided = collect();

        foreach ($this->steps as $step) {
            if ($step->isDecided()) {
                $marks = array_filter([
                    $step->on_behalf_of_name ? 'for '.$step->on_behalf_of_name.' · '.(ApprovalRequestStep::CAPACITIES[$step->capacity] ?? '') : null,
                    $step->decided_by_id && $step->decided_by_id === $this->requested_by ? 'also sent it' : null,
                    ($earlier = $decided->firstWhere('decided_by_id', $step->decided_by_id)) && $step->decided_by_id ? 'also did '.$earlier->name : null,
                ]);
                $chain[] = $link($step->decided_by_name ?? '—', $step->holder(), match ($step->outcome) {
                    'approved' => 'done', default => $step->outcome
                },
                    $step->decided_at, $step->note, implode(' · ', $marks) ?: null);
                $decided->push($step);

                continue;
            }

            $approver = $step->approver();
            $chain[] = match (true) {
                $open && $step->isWaiting() => $link($approver?->name ?? 'No approver yet', $step->holder(), 'waiting', null, null, implode(' · ', array_filter([
                    ($standIn = $step->standIn()) ? "or {$standIn->name}, standing in" : null, $this->approverChangedSince($step),
                ])) ?: null),
                $open => $link($approver?->name ?? 'No approver yet', $step->holder(), 'upcoming'),
                $step->isWaiting() && in_array($this->status, self::NOT_DECIDED, true) => $link('Not decided', $step->holder(), $this->status, $this->decided_at),
                default => $link('Not reached', $step->holder(), 'unreached'),
            };
        }

        return $chain;
    }

    /** "approver changed from Lim Siew Peng on 24 Dec 2026": the step's approver changed while it waited (the last change), or null. */
    private function approverChangedSince(ApprovalRequestStep $step): ?string
    {
        $change = $step->flowStep?->changes()->where('changed_at', '>', $step->reached_at)->reorder()->latest('changed_at')->latest('id')->first();

        return $change?->from_name ? 'approver changed from '.$change->from_name.' on '.$change->changed_at->format('d M Y') : null;
    }

    /**
     * Why it can't be approved as it stands, or null: it is checked again before each approval, as things may have
     * changed since it was sent (a worker's permit, the receiving contractor of a transfer).
     */
    public function problem(): ?string
    {
        return $this->subject->approvalCheck();
    }

    /**
     * The step it waits at is decided by its approver while they may, by their stand-in while they are away, or by any
     * Super Admin for them (capacityOf); their own application, or a second step of it, too.
     */
    public function canBeDecidedBy(User $user): bool
    {
        return $this->capacityOf($user) !== null;
    }

    /** As what $user may decide the step it waits at (ApprovalFlowStep::capacityOf), or null: it waits at none, or they may not. */
    public function capacityOf(User $user): ?string
    {
        $step = $this->currentStep();

        return match (true) {
            $step === null => null,
            $step->flowStep !== null => $step->flowStep->capacityOf($user),
            default => $user->isSuperAdmin() ? 'super_admin' : null,
        };
    }

    /** Whether whoever decides it may reject it for good: where its kind's setup allows it (can_reject). */
    public function canBeRejected(): bool
    {
        return (bool) ($this->currentStep()?->flowStep?->flow ?? ApprovalFlow::ofType((string) $this->flow_type))?->can_reject;
    }

    /** Whether $user may take it back to its draft, to change it: it still waits, and they sent it, or they are a Super Admin. */
    public function canBeTakenBackBy(User $user): bool
    {
        return (bool) $this->subject?->canBeTakenBack() && $this->currentStep() !== null && ($this->requested_by === $user->id || $user->isSuperAdmin());
    }

    /** Whether $user decides the step it waits at as someone else's: its approver's stand-in, or a Super Admin for them. */
    public function decidesForSomeoneElse(User $user): bool
    {
        return in_array($this->capacityOf($user), ['stand_in', 'super_admin'], true);
    }

    /** Anyone with a part in it (scopeVisibleTo). */
    public function isVisibleTo(User $user): bool
    {
        return $user->isSuperAdmin() || $this->requested_by === $user->id || $this->canBeDecidedBy($user)
            || $this->steps->contains(fn (ApprovalRequestStep $step) => ($step->reached_at && $step->flowStep?->approver_id === $user->id)
                || $step->decided_by_id === $user->id || $step->on_behalf_of_id === $user->id);
    }

    /** Who decided a step of it for $user, its approver ("Redzuan Rahman (Super Admin)"), or null: marked in their list. */
    public function decidedForBy(User $user): ?string
    {
        $step = $this->steps->last(fn (ApprovalRequestStep $step) => $step->on_behalf_of_id === $user->id);

        return $step ? $step->decided_by_name.' ('.(ApprovalRequestStep::CAPACITIES[$step->capacity] ?? '').')' : null;
    }

    /** Who decided it (or took it back), as the decision notice and callout say: "Datuk Hamid", "Redzuan for Datuk Hamid". */
    public function deciderLabel(): string
    {
        $last = $this->status !== 'taken_back' ? $this->steps->filter->isDecided()->last() : null;

        return $last?->deciderLabel() ?? $this->decided_by_name ?? '—';
    }

    /** $subject was cancelled: its request still open is withdrawn. */
    public static function withdrawFor(Model $subject): void
    {
        static::openFor($subject)->get()->each->withdraw();
    }

    /**
     * $subject (GoesForApproval) is sent for approval by $by: a request for a new round, with its
     * kind's steps as they are now copied into it, the first reached. Its approver is told, even when they sent it.
     */
    public static function send(Model $subject, User $by): self
    {
        $type = $subject->approvalFlowType();
        $flow = ApprovalFlow::with('steps')->where('type', $type)->firstOrFail();

        $request = DB::transaction(function () use ($subject, $by, $type, $flow) {
            $round = (int) ApprovalRequestStep::where('subject_type', $subject->getMorphClass())->where('subject_id', $subject->getKey())->max('round') + 1;
            $request = static::create([
                'subject_type' => $subject->getMorphClass(), 'subject_id' => $subject->getKey(), 'flow_type' => $type, 'round' => $round,
                'requested_by' => $by->id, 'requested_by_name' => $by->name, 'requested_at' => now(), 'status' => 'pending',
            ]);

            $request->copySteps($flow);

            return $request;
        });

        $request->load(self::WITH_APPROVERS);
        $request->notifyApproverOf($request->currentStep());

        return $request;
    }

    /**
     * Its round's steps, copied from its kind's setup as it is now, the first reached. Not in the Activity Logs: the
     * request itself is, and each step once it is decided.
     */
    private function copySteps(ApprovalFlow $flow): void
    {
        ActivityLog::withoutRecording(fn () => $flow->steps->values()->each(fn (ApprovalFlowStep $step, int $i) => $this->steps()->create([
            'subject_type' => $this->subject_type, 'subject_id' => $this->subject_id, 'round' => $this->round,
            'approval_flow_step_id' => $step->id, 'sort' => $i + 1, 'name' => $step->name, 'reached_at' => $i === 0 ? $this->requested_at : null,
        ])));
    }

    /**
     * Runs $work in one transaction with $subject, then its open requests, locked for update, in that order wherever
     * either changes (deciding, withdrawing, cancelling), so two people acting at once can't both succeed nor wait on
     * each other. $work gets $subject read again under the lock, to check it still stands.
     */
    public static function locking(Model $subject, callable $work): mixed
    {
        return DB::transaction(function () use ($subject, $work) {
            $locked = $subject->newQuery()->lockForUpdate()->findOrFail($subject->getKey());
            static::openFor($subject)->lockForUpdate()->pluck('id');

            return $work($locked);
        });
    }

    /** $subject's requests not yet decided. */
    private static function openFor(Model $subject): Builder
    {
        return static::where('subject_type', $subject->getMorphClass())->where('subject_id', $subject->getKey())->whereIn('status', self::OPEN);
    }

    /** @return ?string Why it wasn't approved (decided meanwhile, or it can't be as it stands), or null once it is. */
    public function approve(User $by, ?string $note = null): ?string
    {
        return $this->decide($by, 'approved', $note);
    }

    /** @return ?string Why it wasn't rejected (decided meanwhile), or null once it is. */
    public function reject(User $by, string $note): ?string
    {
        return $this->decide($by, 'rejected', $note);
    }

    /**
     * Returned for correction by $by, with their reason: the application is a draft again, and whoever sent it is told.
     *
     * @return ?string Why it wasn't returned (decided meanwhile), or null once it is.
     */
    public function returnForCorrection(User $by, string $reason): ?string
    {
        return $this->decide($by, 'returned', $reason);
    }

    /**
     * Taken back by $by before it is decided, to change it: the round ends with nothing more decided, and the
     * application is a draft again. Its sender is told when a Super Admin took it back for them.
     *
     * @return ?string Why it wasn't taken back (decided meanwhile), or null once it is.
     */
    public function takeBack(User $by): ?string
    {
        $problem = self::locking($this->subject, function (Model $subject) use ($by) {
            $request = static::with(self::WITH_APPROVERS)->lockForUpdate()->findOrFail($this->id);
            if (! $request->currentStep()) {
                return $request->alreadyDecidedMessage();
            }
            abort_unless($request->canBeTakenBackBy($by), 403);

            $request->update(['status' => 'taken_back', 'decided_by' => $by->id, 'decided_by_name' => $by->name, 'decided_at' => now()]);
            $subject->backToDraft();
            $subject->takenBack($by);

            return null;
        });

        if ($problem === null) {
            $this->closeRequestNotifications();
            $this->refresh()->load(self::withDetails());
            if (! $this->requester?->is($by)) {
                $this->requester?->notify(new ApprovalDecided($this));
            }
        }

        return $problem;
    }

    /**
     * Where it waits, as said when it is sent: "Approved by CEO (Datuk Hamid)", with their stand-in while they are away
     * ("(Datuk Hamid, or Nor Azman standing in)"), or that the step has no approver yet.
     */
    public function sentToLabel(): string
    {
        $step = $this->currentStep();

        return match (true) {
            $step === null => 'nothing to decide',
            ($approver = $step->approver()) !== null => "{$step->name} ({$approver->name}".(($standIn = $step->standIn()) ? ", or {$standIn->name} standing in" : '').')',
            default => "{$step->name}, which has no approver yet: a Super Admin can decide it",
        };
    }

    /** "Already decided by Datuk Hamid on 24 Dec 2026, 3:10 pm.": what someone deciding after the first decision is told. */
    public function alreadyDecidedMessage(): string
    {
        $last = $this->steps->filter->isDecided()->last();
        $by = $last?->decided_by_name ?? $this->decided_by_name;
        $at = $last?->decided_at ?? $this->decided_at;

        return match (true) {
            $this->status === 'withdrawn' => 'It was withdrawn on '.$this->decided_at?->format('d M Y').'.',
            $this->status === 'taken_back' => "It was taken back by {$this->decided_by_name} on {$this->decided_at?->format('d M Y, g:i a')}, to change it.",
            $by !== null && $at !== null => "Already decided by {$by} on {$at->format('d M Y, g:i a')}.",
            default => 'It is no longer waiting for a decision.',
        };
    }

    /** Staff cancelled what they asked for before it was decided (call it within locking, with the application). */
    public function withdraw(): void
    {
        if (in_array($this->status, self::OPEN, true)) {
            $this->update(['status' => 'withdrawn', 'decided_at' => now()]);
            $this->closeRequestNotifications();
        }
    }

    /**
     * The step it waits at is decided by $by, under the lock (locking): checked again there, so the first decision
     * counts and a later one changes nothing (its message is returned), nor falls on the step after the one it was read
     * at. Approved, it goes on to the next step, whose approver is told, or after the last the application is approved
     * (GoesForApproval::approvedByAll) and whoever asked is told; rejected, it ends there; returned, it goes back to its
     * draft, and they are told why. A decision for someone else (by the approver's stand-in, or a Super Admin) is marked
     * so and logged as done for them, and they are told. Notices go out once it is saved.
     */
    private function decide(User $by, string $outcome, ?string $note): ?string
    {
        $note = trim((string) $note) ?: null;
        $seen = $this->currentStep();
        $notices = self::locking($this->subject, function (Model $subject) use ($by, $outcome, $note, $seen) {
            $request = static::with(self::WITH_APPROVERS)->lockForUpdate()->findOrFail($this->id);
            $step = $request->currentStep();

            if (! $step || ($seen && ! $seen->is($step))) {
                return $request->alreadyDecidedMessage();
            }
            $capacity = $request->capacityOf($by);
            abort_unless($capacity !== null && ($outcome !== 'rejected' || $request->canBeRejected()), 403);
            if ($outcome === 'approved' && ($problem = $subject->approvalCheck())) {
                return "Can't approve: {$problem}";
            }

            $approver = $step->approver();
            $forSomeoneElse = $capacity !== 'approver';
            $record = fn () => $step->update([
                'outcome' => $outcome, 'decided_by_id' => $by->id, 'decided_by_name' => $by->name,
                'on_behalf_of_id' => $forSomeoneElse ? $approver?->id : null, 'on_behalf_of_name' => $forSomeoneElse ? $approver?->name : null,
                'capacity' => $capacity, 'note' => $note, 'decided_at' => now(),
            ]);
            $forSomeoneElse && $approver ? ActivityLog::actingFor($approver, $record) : $record();
            $subject->stepDecided($step);

            $next = $outcome === 'approved' ? $request->steps->first(fn (ApprovalRequestStep $later) => $later->sort > $step->sort && ! $later->isDecided()) : null;
            $notices = [];

            if ($next) {
                ActivityLog::withoutRecording(fn () => $next->update(['reached_at' => now()]));
                $notices[] = fn () => $request->notifyApproverOf($next);
            } else {
                $request->update(['status' => $outcome, 'decided_by' => $by->id, 'decided_by_name' => $by->name, 'decided_at' => now(), 'decision_note' => $note]);
                match ($outcome) {
                    'approved' => $subject->approvedByAll($by, $note),
                    'rejected' => $subject->rejectedInApproval($by, (string) $note),
                    'returned' => $subject->backToDraft(),
                };
                if (! $request->requester?->is($by)) {
                    $notices[] = fn () => $request->requester?->notify(new ApprovalDecided($request->fresh(self::withDetails())));
                }
            }

            if ($forSomeoneElse && $approver) {
                $notices[] = fn () => $approver->notify(new StepDecidedForYou($request, $step->fresh()));
            }

            return $notices;
        });

        if (is_string($notices)) {
            return $notices;
        }

        $this->closeRequestNotifications();
        array_map(fn (callable $notice) => $notice(), $notices);
        $this->refresh()->load(self::withDetails());

        return null;
    }

    /** The step it waits at has a new approver: they are told it waits for them, and it leaves the last one's unread list (and their stand-in's). */
    public function handOver(): void
    {
        $this->closeRequestNotifications();
        $this->notifyApproverOf($this->currentStep());
    }

    /** Tell the approver of $step, now reached, that it waits for them, and whoever stands in for them today. */
    private function notifyApproverOf(?ApprovalRequestStep $step): void
    {
        if ($approver = $step?->approver()) {
            $approver->notify(new ApprovalRequested($this, $step));
            $step->standIn()?->notify(new ApprovalRequested($this, $step, $approver));
        }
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
