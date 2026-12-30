<?php

namespace App\Models;

use Database\Factories\ApprovalFlowFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * One kind of application's approval setup (Super Admin › Configuration › Approval Steps): its approval steps in order,
 * each with the one user who approves it, and whether its approvers may reject it for good (can_reject). Its approvers
 * decide each step in Notifications (ApprovalRequest).
 */
class ApprovalFlow extends Model
{
    /** @use HasFactory<ApprovalFlowFactory> */
    use HasFactory;

    protected $guarded = [];

    /**
     * The kinds of application that need approval, by type (a subject's morph alias, or "payment_" and a payment
     * request's purpose), grouped by module in menu order: what it is called, the module its approvers need to open
     * (User::MODULES), and where it is. A payment's steps are the same for a renewal's and VDR's.
     *
     * @var array<string, array{label: string, module: string, where: string}>
     */
    public const TYPES = [
        'special_pass' => ['label' => 'Special Pass application', 'module' => 'contractor', 'where' => 'Contractor, Special Pass tab'],
        'leave' => ['label' => 'Leave application', 'module' => 'labour', 'where' => 'Labour, Leave'],
        'local_transfer' => ['label' => 'Local transfer', 'module' => 'local-transfer', 'where' => 'Local Transfer'],
        'vdr_batch' => ['label' => 'VDR batch', 'module' => 'vdr', 'where' => 'VDR'],
        'permit_renewal' => ['label' => 'PLKS renewal', 'module' => 'renewal', 'where' => 'Renewal, PLKS'],
        'outsource_renewal' => ['label' => 'Outsource renewal', 'module' => 'renewal', 'where' => 'Renewal, Outsource'],
        'payment_lanjutan' => ['label' => 'Lanjutan or PLKS payment', 'module' => 'renewal', 'where' => 'Renewal and VDR, Payment Requests'],
        'payment_fomema' => ['label' => 'FOMEMA checkup payment', 'module' => 'renewal', 'where' => 'Renewal and VDR, Payment Requests'],
        'payment_fomema_appeal' => ['label' => 'FOMEMA appeal payment', 'module' => 'renewal', 'where' => 'Renewal and VDR, Payment Requests'],
        'payment_green_card' => ['label' => 'Green card payment', 'module' => 'renewal', 'where' => 'Renewal and VDR, Payment Requests'],
    ];

    protected function casts(): array
    {
        return ['can_reject' => 'boolean'];
    }

    /** The setup of a kind of application (a TYPES key). */
    public static function ofType(string $type): ?self
    {
        return static::firstWhere('type', $type);
    }

    /** @return HasMany<ApprovalFlowStep, $this> every step it has had, retired ones too */
    public function allSteps(): HasMany
    {
        return $this->hasMany(ApprovalFlowStep::class)->orderBy('sort');
    }

    /**
     * Who may be picked to approve one of its steps: active Staff and Management who may approve in its module
     * (User::approvalProblem: view only is enough; the CEO needs no module), by name.
     *
     * @return Collection<int, User>
     */
    public function eligibleApprovers(): Collection
    {
        return User::active()->whereIn('role', [User::ROLE_STAFF, User::ROLE_MANAGEMENT])->orderBy('name')->get()
            ->filter(fn (User $user) => $user->approvalProblem($user->isCeo() ? null : $this->module()) === null)->values();
    }

    /** @return HasMany<ApprovalFlowStep, $this> its steps in use, in order */
    public function steps(): HasMany
    {
        return $this->hasMany(ApprovalFlowStep::class)->whereNull('retired_at')->orderBy('sort');
    }

    /**
     * Adds a step before its last one, the final approval (or first, when it has none), approved by $approver.
     */
    public function addStep(string $name, User $approver, User $by): ApprovalFlowStep
    {
        return DB::transaction(function () use ($name, $approver, $by) {
            $last = $this->steps()->reorder('sort', 'desc')->first();
            $step = $this->allSteps()->make(['name' => $name, 'sort' => $last?->sort ?? 1, 'approver_id' => $approver->id])->setRelation('flow', $this);
            $step->save();
            if ($last) {
                ApprovalFlowStep::whereKey($last->id)->update(['sort' => $last->sort + 1]);
            }
            $step->approverNamed(null, $approver, $by);

            return $step;
        });
    }

    /** Puts one of its steps at a new place, counted from 0. Requests already sent keep the order they were sent with. */
    public function moveStep(ApprovalFlowStep $step, int $position): void
    {
        $ids = $this->steps()->pluck('id');
        $from = $ids->search($step->id);
        $to = max(0, min($position, $ids->count() - 1));

        if ($from === false || $from === $to) {
            return;
        }

        DB::transaction(function () use ($ids, $step, $from, $to) {
            $ids->splice($from, 1);
            $ids->splice($to, 0, [$step->id]);
            $ids->each(fn (int $id, int $i) => ApprovalFlowStep::whereKey($id)->update(['sort' => $i + 1]));
            ActivityLog::recordFieldChange($step, 'sort', (string) ($from + 1), (string) ($to + 1));
        });
    }

    public function label(): string
    {
        return self::TYPES[$this->type]['label'] ?? $this->type;
    }

    /** The module its approvers need to open (a User::MODULES key). */
    public function module(): string
    {
        return self::TYPES[$this->type]['module'] ?? '';
    }

    /** Where in SKIM it is: "Renewal, PLKS". */
    public function location(): string
    {
        return self::TYPES[$this->type]['where'] ?? '';
    }
}
