<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Notifications\SetPasswordLink;
use App\Notifications\SystemAlert;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

#[Fillable(['name', 'email', 'role', 'rank', 'position', 'modules', 'view_only_modules', 'deactivated_at', 'access_until', 'password', 'avatar_path', 'notification_preferences', 'menu_layout'])]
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
        self::ROLE_MANAGEMENT => ['label' => 'Management', 'description' => 'The modules ticked below, and the Dashboard. They see every approval request; those whose position is CEO decide them.'],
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
     * The modules whose approval chains have steps for staff positions, and the application that goes through it
     * (its APPROVAL_STEPS), in menu order.
     *
     * @var array<string, class-string<Model>>
     */
    public const APPROVAL_MODULES = ['local-transfer' => LocalTransfer::class, 'vdr' => VdrBatch::class, 'renewal' => PermitRenewal::class];

    /**
     * Ranks in CLAB, highest first: a label on the user, apart from what they can do in SKIM (their role and modules).
     * Shown as "Position" (Super Admin > Users); "position" in the code is the approval step (POSITIONS).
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
     * Super Admin, or by no one when they asked for it on the sign-in page (Forgot password).
     */
    public function sendSetPasswordLink(?User $sentBy = null, bool $isNew = false): void
    {
        $this->notify(new SetPasswordLink(Password::broker($this->passwordBroker())->createToken($this), $isNew, $sentBy?->name));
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
     * transfer, or taken a step of an approval chain. A user who has is only deactivated, never deleted, so their name
     * stays on it.
     */
    public function hasHistory(): bool
    {
        return DB::table('approval_requests')->where('requested_by', $this->id)->orWhere('decided_by', $this->id)->exists()
            || DB::table('vdr_approval_steps')->where('user_id', $this->id)->exists()
            || DB::table('permit_renewal_approval_steps')->where('user_id', $this->id)->exists()
            || DB::table('outsource_renewal_approval_steps')->where('user_id', $this->id)->exists()
            || DB::table('payment_request_approval_steps')->where('user_id', $this->id)->exists()
            || DB::table('local_transfers')->where('requested_by_id', $this->id)->orWhere('hou_user_id', $this->id)->exists();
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

    /** Staff positions with a step in the approval chains (APPROVAL_MODULES). The CEO's step is the CEO's, by rank. */
    public const POSITIONS = [
        'operation' => 'Operation',
        'operation_assistant' => 'Operation Assistant',
        'hou_operation' => 'HOU Operation',
        'finance' => 'Finance',
    ];

    public function positionLabel(): ?string
    {
        return self::POSITIONS[$this->position] ?? null;
    }

    /**
     * Staff or Management in a position who open $module and may change it (not view only there), still active:
     * those who do its step in that module's approval chain.
     */
    public static function inPosition(string $position, string $module)
    {
        return static::active()->whereIn('role', [self::ROLE_STAFF, self::ROLE_MANAGEMENT])->where('position', $position)
            ->whereJsonContains('modules', $module)
            ->where(fn (Builder $query) => $query->whereNull('view_only_modules')->orWhereJsonDoesntContain('view_only_modules', $module));
    }

    /** Users ranked CEO, still active: each approval request goes to all of them, and only they decide it. */
    public static function approvers()
    {
        return static::active()->where('rank', 'ceo');
    }

    /**
     * Each staff position's steps in each approval chain (APPROVAL_MODULES), with who holds them now: as inPosition (in
     * the position, may change the module, active), from one query of the users. Applications reaching a step no one
     * holds wait there. The CEO's step is the CEO's (approvers).
     *
     * @return list<array{module: string, label: string, actions: string, holders: list<int>}>
     */
    public static function approvalStepCover(): array
    {
        $staff = static::active()->whereIn('role', [self::ROLE_STAFF, self::ROLE_MANAGEMENT])->whereNotNull('position')
            ->get(['id', 'role', 'position', 'modules', 'view_only_modules']);
        $cover = [];

        foreach (self::APPROVAL_MODULES as $module => $application) {
            $byPosition = collect($application::APPROVAL_STEPS)->filter(fn (array $step) => $step['position'] !== null)->groupBy('position', true);

            foreach ($byPosition as $position => $steps) {
                $cover[] = [
                    'module' => $module,
                    'label' => self::MODULES[$module].': '.self::POSITIONS[$position],
                    'actions' => $steps->pluck('action')->join(', ', ' and '),
                    'holders' => $staff->filter(fn (User $user) => $user->position === $position && $user->canEdit($module))
                        ->pluck('id')->values()->all(),
                ];
            }
        }

        return $cover;
    }

    /**
     * Tells active Super Admins, in their notifications, what holds up approvals: no one whose position is CEO (approval
     * requests wait for a decision), and approval steps no one holds (what reaches them waits there). Sent by skim:alerts
     * each morning, and right after a change in Super Admin > Users. Each alert once a day; the steps' again the same
     * day only if they change.
     *
     * @return int The alerts sent.
     */
    public static function alertApprovalGaps(): int
    {
        $today = today()->toDateString();
        $alerts = [];

        if (! self::approvers()->exists()) {
            $alerts[] = new SystemAlert(
                key: 'no-ceo:'.$today,
                title: "No one's position is CEO",
                text: "Only users whose position is CEO decide approval requests, so requests wait until someone's is. Edit the CEO's user and set their position to CEO.",
                url: route('users.index'),
                action: 'View users',
            );
        }

        $unheld = collect(self::approvalStepCover())->filter(fn (array $step) => $step['holders'] === [])
            ->map(fn (array $step) => "{$step['label']} ({$step['actions']})")->values();

        if ($unheld->isNotEmpty()) {
            $alerts[] = new SystemAlert(
                key: 'steps-without-holder:'.$today.':'.md5($unheld->join('|')),
                title: $unheld->count() === 1 ? 'No one holds an approval step' : "No one holds {$unheld->count()} approval steps",
                text: $unheld->join('; ').'. What reaches '.($unheld->count() === 1 ? 'it' : 'them').' waits there until someone is given the step: '
                    .'edit a Staff or Management user who may change the module, and set their approval step.',
                url: route('users.index'),
                action: 'View users',
            );
        }

        if ($alerts === []) {
            return 0;
        }

        $admins = static::active()->where('role', self::ROLE_SUPER_ADMIN)->get();

        return array_sum(array_map(fn (SystemAlert $alert) => $alert->sendTo($admins), $alerts));
    }

    /** Ranked CEO and still active: decides approval requests (ApprovalRequest::canBeDecidedBy). */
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
