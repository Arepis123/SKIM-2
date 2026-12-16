<?php

namespace App\Livewire\Users;

use App\Livewire\Concerns\SignsUsersOut;
use App\Livewire\Concerns\SuperAdminOnly;
use App\Models\ActivityLog;
use App\Models\SignIn;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

/**
 * Super Admin > Users > Add user, or Edit: who they are (name, email, rank in CLAB) and what they can do (their role,
 * and for Staff and Management the modules they open, those they may only view, and their step in the approval chains
 * of the modules they may change; all four can be copied from a colleague), until when (for auditors, interns or
 * contract staff), and for one already added their sign-ins, with "Sign out everywhere". A new user is emailed a
 * link to set their password. Super Admin can't change their own role: there is always one Super Admin. A save that
 * leaves no one whose position is CEO, or an approval step with no one holding it, is told to Super Admins in their
 * notifications.
 */
#[Layout('layouts.app')]
class Form extends Component
{
    use SignsUsersOut;
    use SuperAdminOnly;

    /** The user being edited, or null for a new one. */
    #[Locked]
    public ?int $userId = null;

    public string $name = '';

    public string $email = '';

    /** A User::RANKS key, or '' for none. */
    public string $rank = '';

    /** A User::ROLES key. */
    public string $role = User::ROLE_STAFF;

    /** @var list<string> User::MODULES keys: Staff and Management */
    public array $modules = [];

    /** @var list<string> Of the modules ticked, those they may only view: they can't add, change or delete there. */
    public array $viewOnly = [];

    /** A User::POSITIONS key, or '' for none: staff with VDR or Renewal only. */
    public string $position = '';

    /**
     * The last day they may sign in (Y-m-d), or null for no end, as the date picker's clear button sends: the day
     * after, the account deactivates itself.
     */
    public ?string $accessUntil = null;

    /** A colleague's id, picked to copy their access (updatedCopyFrom): emptied again once copied. */
    public string $copyFrom = '';

    /** Whose access was copied last, for the note under the picker. */
    #[Locked]
    public ?string $copiedFrom = null;

    public function mount(?User $user = null): void
    {
        if (! $user?->exists) {
            return;
        }

        $this->userId = $user->id;
        $this->name = $user->name;
        $this->email = $user->email;
        $this->rank = (string) $user->rank;
        $this->role = $user->role;
        $this->modules = $user->modules ?? [];
        $this->viewOnly = $user->view_only_modules ?? [];
        $this->position = (string) $user->position;
        $this->accessUntil = $user->access_until?->toDateString();
    }

    /**
     * Active Staff and Management to copy access from, by name: not the user being edited.
     *
     * @return Collection<int, User>
     */
    #[Computed]
    public function copySources(): Collection
    {
        return User::active()->whereIn('role', [User::ROLE_STAFF, User::ROLE_MANAGEMENT])
            ->when($this->userId, fn ($query) => $query->whereKeyNot($this->userId))
            ->orderBy('name')->get(['id', 'name', 'role', 'modules', 'view_only_modules', 'position']);
    }

    /** A colleague picked: their role, modules, view only and approval step fill the form, to check, then save. Not their rank. */
    public function updatedCopyFrom(): void
    {
        abort_if($this->isSelf(), 403);

        $from = $this->copySources->firstWhere('id', (int) $this->copyFrom);
        $this->copyFrom = '';

        if (! $from) {
            return;
        }

        $this->role = $from->role;
        $this->modules = $from->modules ?? [];
        $this->viewOnly = $from->view_only_modules ?? [];
        $this->position = (string) $from->position;
        $this->copiedFrom = $from->name;
        $this->resetErrorBag(['role', 'modules', 'viewOnly.*', 'position']);
    }

    /** A module unticked is no longer view only either. */
    public function updatedModules(): void
    {
        $this->viewOnly = array_values(array_intersect($this->viewOnly, $this->modules));
    }

    #[Computed]
    public function editing(): ?User
    {
        return $this->userId ? User::findOrFail($this->userId) : null;
    }

    /**
     * Their latest sign-ins and refused attempts, newest first.
     *
     * @return Collection<int, SignIn>
     */
    #[Computed]
    public function signIns(): Collection
    {
        return $this->editing?->signIns()->latest('attempted_at')->latest('id')->limit(10)->get() ?? new Collection;
    }

    /**
     * The latest of what they added, changed, deleted, exported or downloaded (Activity Logs has the rest).
     *
     * @return Collection<int, ActivityLog>
     */
    #[Computed]
    public function activity(): Collection
    {
        return $this->editing ? ActivityLog::where('user_id', $this->editing->id)->latest('occurred_at')->latest('id')->limit(10)->get() : new Collection;
    }

    /** Wrong passwords typed for them in the last 30 days. */
    #[Computed]
    public function wrongPasswords(): int
    {
        return $this->editing?->signIns()->where('outcome', 'wrong_password')->where('attempted_at', '>=', now()->subDays(30))->count() ?? 0;
    }

    /** Super Admin can't change their own role or modules, so SKIM always has a Super Admin. */
    public function isSelf(): bool
    {
        return $this->editing?->is(auth()->user()) ?? false;
    }

    /** Whether the role is given modules one by one: Staff and Management (Super Admin open every one). */
    public function picksModules(): bool
    {
        return $this->role !== User::ROLE_SUPER_ADMIN;
    }

    /**
     * The modules ticked that they may change, not only view.
     *
     * @return list<string>
     */
    public function editableModules(): array
    {
        return array_values(array_diff($this->modules, $this->viewOnly));
    }

    /**
     * Whether the approval step applies: Staff or Management who may change a module with an approval chain (Local
     * Transfer, VDR, Renewal). Viewing one only gives no step in it.
     */
    public function hasApprovalModule(): bool
    {
        return $this->picksModules() && array_intersect($this->editableModules(), array_keys(User::APPROVAL_MODULES)) !== [];
    }

    /**
     * What their approval step is in each chain of the modules they may change, as the chains differ: "VDR: step 1 of 5, Receive",
     * or that a chain has no step for it (Operation Assistant in Renewal).
     *
     * @return list<string>
     */
    public function stepsInChains(): array
    {
        if (! $this->hasApprovalModule() || ! isset(User::POSITIONS[$this->position])) {
            return [];
        }

        $lines = [];

        foreach (User::APPROVAL_MODULES as $module => $application) {
            if (! in_array($module, $this->editableModules(), true)) {
                continue;
            }

            $chain = array_values($application::APPROVAL_STEPS);
            $mine = array_keys(array_filter($chain, fn (array $step) => $step['position'] === $this->position));
            $name = User::MODULES[$module];

            $lines[] = $mine === []
                ? "{$name}: no step for ".User::POSITIONS[$this->position]
                : "{$name}: ".Str::plural('step', count($mine)).' '.collect($mine)->map(fn (int $index) => $index + 1)->join(', ', ' and ')
                    .' of '.count($chain).', '.collect($mine)->map(fn (int $index) => $chain[$index]['action'])->join(', ', ' and ');
        }

        return $lines;
    }

    public function submit()
    {
        $user = $this->editing ?? new User;

        $this->name = Str::squish($this->name);
        $this->email = Str::lower(trim($this->email));

        if ($this->isSelf()) {
            $this->role = $user->role;
            $this->modules = $user->modules ?? [];
            $this->viewOnly = $user->view_only_modules ?? [];
            $this->accessUntil = $user->access_until?->toDateString();
        }

        // A date already set may have passed (they are deactivated); a new one can't be in the past.
        $newEnd = filled($this->accessUntil) && $this->accessUntil !== $user->access_until?->toDateString();

        // Staff need a module; Management may have the Dashboard alone.
        $staff = $this->role === User::ROLE_STAFF;

        $this->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'rank' => ['nullable', Rule::in(array_keys(User::RANKS))],
            'role' => ['required', Rule::in(array_keys(User::ROLES))],
            'modules' => $staff ? ['required', 'array', 'min:1'] : ['array'],
            'modules.*' => [Rule::in(array_keys(User::MODULES))],
            'viewOnly' => ['array'],
            'viewOnly.*' => [Rule::in($this->modules)],
            'position' => ['nullable', Rule::in(array_keys(User::POSITIONS))],
            'accessUntil' => ['nullable', 'date_format:Y-m-d', ...($newEnd ? ['after_or_equal:today'] : [])],
        ], [
            'modules.required' => 'Tick at least one module.',
            'modules.min' => 'Tick at least one module.',
            'accessUntil.after_or_equal' => 'Pick today or a later day.',
        ], ['rank' => 'position', 'position' => 'approval step', 'accessUntil' => 'access until']);

        $isNew = ! $user->exists;

        $user->fill([
            'name' => $this->name,
            'email' => $this->email,
            'rank' => $this->rank ?: null,
            'role' => $this->role,
            // In menu order, whatever order they were ticked in
            'modules' => $this->picksModules() ? array_values(array_intersect(array_keys(User::MODULES), $this->modules)) : null,
            'view_only_modules' => $this->picksModules() ? array_values(array_intersect(array_keys(User::MODULES), $this->modules, $this->viewOnly)) ?: null : null,
            'position' => $this->hasApprovalModule() && $this->position !== '' ? $this->position : null,
            'access_until' => $this->accessUntil ?: null,
        ]);

        if ($isNew) {
            // Unknown to anyone until they set their own from the emailed link
            $user->password = Str::random(40);
        }

        $user->save();
        User::alertApprovalGaps();

        if (! $isNew) {
            session()->flash('toast', "Saved {$user->name}.");

            return $this->redirectRoute('users.index', navigate: true);
        }

        try {
            $user->sendSetPasswordLink(auth()->user(), isNew: true);
            session()->flash('toast', "Added {$user->name}. They have been emailed a link to set their password.");
        } catch (Throwable $e) {
            report($e);
            session()->flash('toast', "Added {$user->name}, but the email couldn't be sent: check SKIM's mail settings, then use \"Email the link again\".");
            session()->flash('toast_variant', 'warning');
        }

        return $this->redirectRoute('users.index', navigate: true);
    }

    public function render()
    {
        return view('livewire.users.form')->title($this->editing ? 'Edit '.$this->editing->name : 'Add user');
    }
}
