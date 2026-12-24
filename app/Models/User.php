<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Notifications\SetPasswordLink;
use App\Notifications\SystemAlert;
use App\Support\StatusLists;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

#[Fillable(['name', 'email', 'role', 'rank', 'modules', 'view_only_modules', 'deactivated_at', 'access_until', 'password', 'avatar_path', 'notification_preferences', 'menu_layout', 'table_columns', 'email_templates'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'notification_preferences' => 'array',
            'table_columns' => 'array',
            'email_templates' => 'array',
            'modules' => 'array',
            'view_only_modules' => 'array',
            'deactivated_at' => 'datetime',
            'access_until' => 'date',
            'last_signed_in_at' => 'datetime',
            'signed_out_everywhere_at' => 'datetime',
        ];
    }

    /**
     * Two-letter initials for avatars (e.g. "Test User" -> "TU").
     */
    public function initials(): string
    {
        return Str::of($this->name)
            ->explode(' ')
            ->take(2)
            ->map(fn (string $word) => Str::upper(Str::substr($word, 0, 1)))
            ->implode('');
    }

    /**
     * Public URL of the uploaded profile picture, or null to fall back to initials.
     */
    public function avatarUrl(): ?string
    {
        // asset() follows the current host/port, unlike Storage::url() which uses APP_URL.
        return $this->avatar_path ? asset('storage/'.$this->avatar_path) : null;
    }

    /**
     * Email notification options shown on the Settings page, with their defaults.
     * "security" is always on and cannot be turned off.
     */
    public const NOTIFICATION_DEFAULTS = [
        'applications' => true,
        'reminders' => true,
        'announcements' => false,
        'security' => true,
    ];

    /** Saved preferences merged over the defaults. */
    public function notificationPreferences(): array
    {
        return array_merge(self::NOTIFICATION_DEFAULTS, $this->notification_preferences ?? [], ['security' => true]);
    }

    /** Settings > Menu: how the menu is shown. Saved to the account, so it follows the user to any device. */
    public const MENU_LAYOUTS = [
        'sidebar' => 'Sidebar',
        'boxes' => 'Boxes',
    ];

    /**
     * Boxes: no sidebar, only the header; Home shows the modules as large boxes.
     * Management also have the Dashboard as a box.
     */
    public function usesBoxMenu(): bool
    {
        return $this->menu_layout === 'boxes';
    }

    public const ROLE_MANAGEMENT = 'management';

    public const ROLE_STAFF = 'staff';

    public const ROLE_SUPER_ADMIN = 'super_admin';

    /** Each role, as Super Admin > Users names it: what the user can do. */
    public const ROLES = [
        self::ROLE_STAFF => ['label' => 'Staff', 'description' => 'The modules ticked below.'],
        self::ROLE_MANAGEMENT => ['label' => 'Management', 'description' => 'The modules ticked below, and the Dashboard. The one whose position is CEO decides the approval requests that reach them.'],
        self::ROLE_SUPER_ADMIN => ['label' => 'Super Admin', 'description' => 'Every module, and the Super Admin menu.'],
    ];

    /**
     * The modules Staff and Management are given one by one in Super Admin > Users, by their key in App\Support\Menu.
     * Super Admin open every one.
     */
    public const MODULES = [
        'contractor' => 'Contractor',
        'labour' => 'Labour',
        'local-transfer' => 'Local Transfer',
        'vdr' => 'VDR',
        'g1g3' => 'G1G3',
        'renewal' => 'Renewal',
        'finance' => 'Finance',
    ];

    /**
     * Ranks in CLAB, highest first: a label on the user, apart from what they can do in SKIM (their role and modules).
     * Shown as "Position" (Super Admin > Users); users.position, until 24 Dec 2026, was their approval step.
     */
    public const RANKS = [
        'ceo' => 'CEO',
        'general_manager' => 'General Manager',
        'manager' => 'Manager',
        'executive' => 'Executive',
        'staff' => 'Staff',
    ];

    public function rankLabel(): ?string
    {
        return self::RANKS[$this->rank] ?? null;
    }

    public function roleLabel(): string
    {
        return self::ROLES[$this->role]['label'] ?? $this->role;
    }

    /** What the user can do, in a few words: Super Admin > Users lists it beside their role. */
    public function accessSummary(): string
    {
        if ($this->isSuperAdmin()) {
            return 'Every module and the Super Admin menu';
        }

        $names = fn (array $keys): array => array_values(array_intersect_key(self::MODULES, array_flip($keys)));
        $modules = $names($this->modules ?? []);
        $viewOnly = $names(array_intersect($this->modules ?? [], $this->view_only_modules ?? []));

        $summary = $this->isManagement()
            ? 'Dashboard'.match (count($modules)) {
                0 => ' only',
                count(self::MODULES) => ' and all modules',
                default => ', '.implode(', ', $modules),
            }
        : match (count($modules)) {
            0 => 'No modules yet',
            count(self::MODULES) => 'All modules',
            default => implode(', ', $modules),
        };

        return match (count($viewOnly)) {
            0 => $summary,
            count($modules) => $summary.(count($modules) === 1 ? ', view only' : ', all view only'),
            default => $summary.' (view only: '.implode(', ', $viewOnly).')',
        };
    }

    /** Whether this user opens a module (a MODULES key). */
    public function canOpen(string $module): bool
    {
        return $this->isSuperAdmin() || in_array($module, $this->modules ?? [], true);
    }

    /**
     * Whether this user may add, change or delete anything in a module they open: not when Super Admin set it to
     * view only for them (Super Admin > Users), where they see everything but every button that writes is gone.
     */
    public function canEdit(string $module): bool
    {
        return $this->isSuperAdmin() || ($this->canOpen($module) && ! in_array($module, $this->view_only_modules ?? [], true));
    }

    /**
     * Whether they may tick a status in $module now (Super Admin > Configuration > Status Lists): still active, their
     * access not ended, and they may change the module (not view only there).
     */
    public function canTickIn(string $module): bool
    {
        return ! $this->isDeactivated() && ! $this->accessHasEnded() && $this->canEdit($module);
    }

    /**
     * Why they couldn't approve a step of a kind of application whose module is $module (null for the CEO's step, which
     * needs none), or null: deactivated, their access ended, or they don't open the module. Viewing it only is enough.
     */
    public function approvalProblem(?string $module): ?string
    {
        return match (true) {
            $this->isDeactivated() => "{$this->name} is deactivated.",
            $this->accessHasEnded() => "{$this->name}'s access ended on {$this->access_until->format('d M Y')}.",
            $module !== null && ! $this->canOpen($module) => "{$this->name} doesn't open ".self::MODULES[$module].'.',
            default => null,
        };
    }

    /** Deactivated in Super Admin > Users: they can't sign in, and are no longer sent requests or VDR steps. */
    public function isDeactivated(): bool
    {
        return $this->deactivated_at !== null;
    }

    /** They can't sign in, and are signed out wherever they are ("Remember me" too); their name stays on what they did. */
    public function deactivate(): void
    {
        $this->forceFill(['deactivated_at' => now(), 'remember_token' => Str::random(60)])->save();
    }

    /** Past the last day Super Admin gave them (access_until): for auditors, interns or contract staff. */
    public function accessHasEnded(): bool
    {
        return $this->access_until !== null && $this->access_until->lt(today());
    }

    /**
     * Deactivates them once their access has ended, and tells Super Admins, with what that leaves without a holder.
     * Done each night (skim:end-access), and on their next sign-in or page if that comes first.
     *
     * @return bool Whether they were deactivated now.
     */
    public function endAccessIfDue(): bool
    {
        if ($this->isDeactivated() || ! $this->accessHasEnded()) {
            return false;
        }

        // SKIM's doing, not theirs, though it may happen on their own next page
        ActivityLog::asSkim(fn () => $this->deactivate());

        (new SystemAlert(
            key: 'access-ended:'.$this->id.':'.today()->toDateString(),
            title: "{$this->name}'s access ended",
            text: 'Their access was until '.$this->access_until->format('d M Y').', so SKIM deactivated the account. To give them longer, reactivate it in Super Admin > Users and set a new date.',
            url: route('users.edit', $this),
            action: 'View user',
        ))->sendTo(static::active()->where('role', self::ROLE_SUPER_ADMIN)->get());
        self::alertApprovalGaps();

        return true;
    }

    /** Added in Super Admin > Users and hasn't yet set a password from the emailed link (which also confirms the email). */
    public function isInvited(): bool
    {
        return $this->email_verified_at === null;
    }

    public function scopeActive(Builder $query): void
    {
        $query->whereNull('deactivated_at');
    }

    /** Days without a sign-in after which an account is worth a look: still needed, or to deactivate? */
    public const DORMANT_DAYS = 90;

    /** Loaded for dutyNotes(). */
    public const WITH_DUTIES = ['flowSteps.flow', 'statusLists', 'awayPeriods', 'standInPeriods'];

    /** Where the session keeps the time it began (App\Listeners\RecordSignIn), against "Sign out everywhere". */
    public const SESSION_SIGNED_IN_AT = 'signed_in_at';

    /** @return HasMany<SignIn, $this> every sign-in and refused attempt, kept for a year */
    public function signIns(): HasMany
    {
        return $this->hasMany(SignIn::class);
    }

    /** @return HasMany<TrustedBrowser, $this> browsers they signed in on with an emailed code, trusted for a while */
    public function trustedBrowsers(): HasMany
    {
        return $this->hasMany(TrustedBrowser::class);
    }

    /**
     * Active users who have set their password but not signed in for DORMANT_DAYS. One with no sign-in recorded counts
     * only once SKIM has recorded sign-ins for that long (SignIn::recordedSince): before, they may have signed in unseen.
     */
    public function scopeDormant(Builder $query): void
    {
        $cutoff = now()->subDays(self::DORMANT_DAYS);
        $recordedLongEnough = SignIn::recordedSince()?->lte($cutoff) ?? false;

        $query->whereNull('deactivated_at')->whereNotNull('email_verified_at')
            ->where(fn (Builder $query) => $query->where('last_signed_in_at', '<', $cutoff)
                ->when($recordedLongEnough, fn (Builder $query) => $query->orWhereNull('last_signed_in_at')));
    }

    /** Whether "Sign out everywhere" came after a session that began at $signedInAt (a Unix time; 0 when not known). */
    public function wasSignedOutSince(int $signedInAt): bool
    {
        return $this->signed_out_everywhere_at !== null && $signedInAt <= $this->signed_out_everywhere_at->getTimestamp();
    }

    /**
     * Ends every session they have, "Remember me" too: each is signed out on its next request (EnsureAccountIsActive).
     * No browser stays trusted for two-step sign-in, so each asks for an emailed code again. With $newPassword their
     * password stops working as well, and they are emailed a link to set a new one, which can throw if mail fails
     * (they are signed out all the same).
     */
    public function signOutEverywhere(User $by, bool $newPassword = false): void
    {
        $this->forceFill(['signed_out_everywhere_at' => now(), 'remember_token' => Str::random(60)]
            + ($newPassword ? ['password' => Str::random(40)] : []))->save();
        $this->trustedBrowsers()->delete();

        if ($newPassword) {
            $this->sendSetPasswordLink($by);
        }
    }

    /**
     * Emails a link to set their password (Auth\SetPassword): to a new user, or to one who forgot theirs. Sent by a
     * Super Admin, or by no one when they asked for it on the sign-in page (Forgot password). Once sent it is in the
     * Activity Logs, never the link itself.
     */
    public function sendSetPasswordLink(?User $sentBy = null, bool $isNew = false): void
    {
        $this->notify(new SetPasswordLink(Password::broker($this->passwordBroker())->createToken($this), $isNew, $sentBy?->name));

        ActivityLog::recordAction('emailed', match (true) {
            $isNew => 'Welcome email with a link to set their password',
            $sentBy !== null => 'A new link to set their password',
            default => 'A link to set a new password (Forgot password)',
        }, $this);
    }

    /**
     * The password broker (config/auth.php) whose time limit their link has: a week ("invites") while they have never
     * set a password, so a new user has time to start; an hour ("users") once they have, as a reset link usually does.
     */
    public function passwordBroker(): string
    {
        return $this->isInvited() ? 'invites' : 'users';
    }

    /**
     * Whether they have done anything SKIM records by user: sent or decided an approval request, requested a local
     * transfer, received or processed a VDR batch, processed a renewal, decided a step of an approval (or had one decided for
     * them, or did one before 24 Dec 2026: the old_* tables); or they are the approver of a step (Configuration >
     * Approval Steps), or were away or stood in for someone (ApprovalDelegation, kept for good). A user who has is only
     * deactivated, never deleted, so their name stays on it.
     * Being on a status list doesn't count: deleting them takes them off it.
     */
    public function hasHistory(): bool
    {
        return DB::table('approval_flow_steps')->where('approver_id', $this->id)->exists()
            || DB::table('approval_delegations')->where('approver_id', $this->id)->orWhere('stand_in_id', $this->id)->exists()
            || DB::table('approval_requests')->where('requested_by', $this->id)->orWhere('decided_by', $this->id)->exists()
            || DB::table('approval_request_steps')->where('decided_by_id', $this->id)->orWhere('on_behalf_of_id', $this->id)->exists()
            || DB::table('old_vdr_approval_steps')->where('user_id', $this->id)->exists()
            || DB::table('vdr_batches')->where('received_by_id', $this->id)->orWhere('processed_by_id', $this->id)->exists()
            || DB::table('permit_renewals')->where('processed_by_id', $this->id)->exists()
            || DB::table('outsource_renewals')->where('processed_by_id', $this->id)->exists()
            || DB::table('old_permit_renewal_approval_steps')->where('user_id', $this->id)->exists()
            || DB::table('old_outsource_renewal_approval_steps')->where('user_id', $this->id)->exists()
            || DB::table('old_payment_request_approval_steps')->where('user_id', $this->id)->exists()
            || DB::table('local_transfers')->where('requested_by_id', $this->id)->exists()
            || DB::table('receipts')->where('created_by_id', $this->id)->exists()
            || DB::table('payment_advices')->where('created_by_id', $this->id)->exists();
    }

    /** Management can only view the Dashboard. */
    public function isManagement(): bool
    {
        return $this->role === self::ROLE_MANAGEMENT;
    }

    /** Super Admin can do everything: staff pages, the Dashboard and the Super Admin menu. */
    public function isSuperAdmin(): bool
    {
        return $this->role === self::ROLE_SUPER_ADMIN;
    }

    /**
     * The first requesters, who only send applications for approval: Staff who approve no step themselves. Their list of
     * requests is My requests; everyone else's (an approver's, Management's, the CEO's, Super Admin's, and whoever stands
     * in for an approver meanwhile) Approval requests.
     */
    public function sendsForApproval(): bool
    {
        return $this->role === self::ROLE_STAFF && ! $this->isCeo() && ! $this->approvesAStep() && ! $this->isStandingIn();
    }

    /** @return HasMany<ApprovalFlowStep, $this> the approval steps they are the approver of (Configuration > Approval Steps), retired ones too */
    public function flowSteps(): HasMany
    {
        return $this->hasMany(ApprovalFlowStep::class, 'approver_id')->orderBy('approval_flow_id')->orderBy('sort');
    }

    /** Whether they are the approver of a step, one since retired too: requests sent before still reach it. */
    public function approvesAStep(): bool
    {
        return $this->flowSteps()->exists();
    }

    /** The steps they approve now, said once each whatever the kind: "Verified by Finance, Approved by Finance", or null. */
    public function approvesLabel(): ?string
    {
        return $this->flowSteps->whereNull('retired_at')->pluck('name')->unique()->join(', ') ?: null;
    }

    /** @return list<string> the steps they approve now, each with its kinds of application: "Verified by Finance: VDR batch, PLKS renewal" */
    public function approvesByStep(): array
    {
        return $this->flowSteps->whereNull('retired_at')->groupBy('name')
            ->map(fn (Collection $steps, string $name) => $name.': '.$steps->map(fn (ApprovalFlowStep $step) => $step->flow->label())->unique()->join(', '))->values()->all();
    }

    /** @return HasMany<StatusListMember, $this> the status lists they are on (Configuration > Status Lists) */
    public function statusLists(): HasMany
    {
        return $this->hasMany(StatusListMember::class);
    }

    /** @return HasMany<ApprovalDelegation, $this> the periods they are away with someone standing in for them, past ones too */
    public function awayPeriods(): HasMany
    {
        return $this->hasMany(ApprovalDelegation::class, 'approver_id')->orderBy('starts_on')->orderBy('id');
    }

    /** @return HasOne<ApprovalDelegation, $this> the one in force today: an approver has at most one at a time */
    public function awayNow(): HasOne
    {
        return $this->hasOne(ApprovalDelegation::class, 'approver_id')->current()->chaperone('approver');
    }

    /** @return HasMany<ApprovalDelegation, $this> the periods they stand in for someone, past ones too */
    public function standInPeriods(): HasMany
    {
        return $this->hasMany(ApprovalDelegation::class, 'stand_in_id')->orderBy('starts_on')->orderBy('id');
    }

    /** @return list<string> the periods, now and to come, they are away or stand in for someone: "Away 02 Mar 2027 to 13 Mar 2027: Lim Siew Peng stands in" */
    public function standInNotes(): array
    {
        return $this->awayPeriods->reject->isOver()->map(fn (ApprovalDelegation $period) => "Away {$period->dates()}: {$period->stand_in_name} stands in")->toBase()
            ->concat($this->standInPeriods->reject->isOver()->map(fn (ApprovalDelegation $period) => "Stands in for {$period->approver_name}, {$period->dates()}"))->values()->all();
    }

    /**
     * What they have in Configuration > Approvals, a line each: the steps they approve, the status lists they are on,
     * and when they are away or stand in for someone.
     *
     * @return array{approves: list<string>, statusLists: list<string>, standIns: list<string>}
     */
    public function dutyNotes(): array
    {
        $this->loadMissing(self::WITH_DUTIES);

        return ['approves' => $this->approvesByStep(), 'statusLists' => StatusLists::byStatus($this->statusLists->pluck('list_key')), 'standIns' => $this->standInNotes()];
    }

    /** Whether they stand in for an approver today. */
    public function isStandingIn(): bool
    {
        return $this->standInPeriods()->current()->exists();
    }

    /**
     * The user ranked CEO, still active. SKIM has one CEO (Super Admin > Users won't give the position, or access, to a
     * second): they need no module to approve, and only the General Manager stands in for them.
     */
    public static function approvers()
    {
        return static::active()->where('rank', 'ceo');
    }

    /** The CEO (approvers), or null while no one's position is CEO. */
    public static function ceo(): ?self
    {
        return static::approvers()->orderBy('id')->first();
    }

    /** Why $user can't be the CEO as well, or null: another active user's position is CEO already. */
    public static function secondCeoProblem(self $user): ?string
    {
        $ceo = static::approvers()->when($user->exists, fn (Builder $query) => $query->whereKeyNot($user->id))->orderBy('id')->first();

        return $ceo ? "{$ceo->name}'s position is CEO. SKIM has one CEO: change theirs first." : null;
    }

    /**
     * What waits for no one else but them, as they are now (or as a change in Super Admin > Users would leave them,
     * filled in and not saved): the approval steps they approve (Configuration > Approval Steps) and still may; the
     * status lists they may tick from; and the periods they may stand in for someone, now or to come. By what each is,
     * as Users words it.
     *
     * @return array{approves: list<string>, ticks: list<string>, standsIn: list<string>}
     */
    public function duties(): array
    {
        $approves = $this->flowSteps()->with('flow')->get()
            ->filter(fn (ApprovalFlowStep $step) => ($step->retired_at === null || $step->waitingRequests()->exists()) && ApprovalFlowStep::problemFor($this, $step->flow) === null)
            ->map(fn (ApprovalFlowStep $step) => $step->flow->label().': '.$step->name);

        $ticks = array_filter(StatusLists::listsOf($this), fn (string $key) => StatusLists::allows($key, $this));
        // As they are now, or as a change would leave them: not read again from the period
        $standsIn = $this->standInPeriods()->notOver()->with('approver')->get()
            ->filter(fn (ApprovalDelegation $period) => ApprovalDelegation::problemFor($period->approver, $this, ApprovalDelegation::modulesOf($period->approver), $period->ends_on) === null);

        return [
            'approves' => $approves->values()->all(),
            'ticks' => array_values(array_map(fn (string $key) => StatusLists::label($key), $ticks)),
            'standsIn' => $standsIn->map(fn (ApprovalDelegation $period) => "{$period->approver->name}, {$period->dates()}")->values()->all(),
        ];
    }

    /**
     * Tells active Super Admins, in their notifications, what holds up approvals: steps whose approver can't decide them,
     * or that have none (Configuration > Approval Steps: only Super Admins, and a stand-in they
     * named, can until someone else is picked), stand-ins who can't decide for the approver they stand in for (now or
     * from their first day), and status lists with no one on them who may tick them (as for a step). Sent by
     * skim:alerts each morning, and right after a change in Super Admin > Users. Each alert once a day; the steps' again
     * the same day only if they change.
     *
     * @return int The alerts sent.
     */
    public static function alertApprovalGaps(): int
    {
        $today = today()->toDateString();
        $alerts = [];

        $stuck = ApprovalFlowStep::with('flow', 'approver')->orderBy('approval_flow_id')->orderBy('sort')->get()
            ->filter(fn (ApprovalFlowStep $step) => $step->approverProblem() !== null && ($step->retired_at === null || $step->waitingRequests()->exists()))
            ->map(fn (ApprovalFlowStep $step) => $step->flow->label().': '.$step->name.' ('.rtrim($step->approverProblem(), '.')
                .(($standIn = $step->standIn()) ? "; {$standIn->name} stands in until {$step->approver->awayNow->ends_on->format('d M Y')}" : '').')')->values();

        if ($stuck->isNotEmpty()) {
            $alerts[] = new SystemAlert(
                key: 'steps-without-approver:'.$today.':'.md5($stuck->join('|')),
                title: $stuck->count() === 1 ? 'An approval step has no one to decide it' : "{$stuck->count()} approval steps have no one to decide them",
                text: $stuck->join('; ').'. Only Super Admins'.($stuck->contains(fn (string $line) => str_contains($line, ' stands in until ')) ? ', and a stand-in,' : '').' can decide '.($stuck->count() === 1 ? 'it' : 'them')
                    .' until someone else is picked in Configuration > Approval Steps.',
                url: route('configuration', 'approval-steps'),
                action: 'View approval steps',
            );
        }

        $cannot = ApprovalDelegation::notOver()->with('approver', 'standIn')->orderBy('starts_on')->orderBy('id')->get()
            ->filter(fn (ApprovalDelegation $period) => $period->problem() !== null)
            ->map(fn (ApprovalDelegation $period) => "{$period->standIn->name} for {$period->approver->name}, {$period->dates()} (".rtrim($period->problem(), '.').')')->values();

        if ($cannot->isNotEmpty()) {
            $alerts[] = new SystemAlert(
                key: 'stand-ins-who-cannot:'.$today.':'.md5($cannot->join('|')),
                title: $cannot->count() === 1 ? "A stand-in can't decide" : "{$cannot->count()} stand-ins can't decide",
                text: $cannot->join('; ').'. To name someone else, end the period in Configuration > Stand-Ins and add a new one.',
                url: route('configuration', 'stand-ins'),
                action: 'View stand-ins',
            );
        }

        $empty = collect(StatusLists::LISTS)->keys()->filter(fn (string $key) => StatusLists::members($key)->isEmpty())
            ->map(fn (string $key) => StatusLists::label($key))->values();

        if ($empty->isNotEmpty()) {
            $alerts[] = new SystemAlert(
                key: 'empty-status-lists:'.$today.':'.md5($empty->join('|')),
                title: $empty->count() === 1 ? 'A status list has no one on it' : "{$empty->count()} status lists have no one on them",
                text: $empty->join('; ').'. Only Super Admins can tick '.($empty->count() === 1 ? 'it' : 'them')
                    .' until someone who may change the module is added in Configuration > Status Lists.',
                url: route('configuration', 'status-lists'),
                action: 'View status lists',
            );
        }

        if ($alerts === []) {
            return 0;
        }

        $admins = static::active()->where('role', self::ROLE_SUPER_ADMIN)->get();

        return array_sum(array_map(fn (SystemAlert $alert) => $alert->sendTo($admins), $alerts));
    }

    /** Ranked CEO and still active. */
    public function isCeo(): bool
    {
        return $this->rank === 'ceo' && ! $this->isDeactivated();
    }

    /** Landing page after sign-in: Dashboard for Management with the sidebar, Home for everyone else (Super Admin included). */
    public function homeRoute(): string
    {
        return $this->isManagement() && ! $this->usesBoxMenu() ? 'dashboard' : 'home';
    }
}
