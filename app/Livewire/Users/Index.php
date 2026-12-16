<?php

namespace App\Livewire\Users;

use App\Livewire\Concerns\SignsUsersOut;
use App\Livewire\Concerns\SuperAdminOnly;
use App\Models\User;
use Flux\Flux;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Throwable;

/**
 * Super Admin > Users: everyone who signs in to SKIM, with their rank, role and modules, and when they last signed in.
 * Super Admin add a user (Form; they are emailed a link to set their password), edit one, email a new link, sign one out
 * everywhere, and deactivate one who has left: they can't sign in, and their name stays on what they did. Before that,
 * they see the approval steps the user holds and who else does. Only a user who has done nothing SKIM records is
 * deleted. Super Admin never deactivate or delete themselves, so there is always one. A change that leaves no one whose
 * position is CEO, or an approval step with no one holding it, is told to Super Admins in their notifications
 * (User::alertApprovalGaps).
 */
#[Layout('layouts.app')]
#[Title('Users')]
class Index extends Component
{
    use SignsUsersOut;
    use SuperAdminOnly;
    use WithPagination;

    /** The status filter: active (has set a password), invited (not yet), deactivated, or active but long unused. */
    public const STATUSES = ['active' => 'Active', 'invited' => 'Invited', 'deactivated' => 'Deactivated', 'dormant' => 'Not signed in for 90 days'];

    private const FILTERS = ['search', 'role', 'status'];

    #[Url(except: '')]
    public string $search = '';

    /** A User::ROLES key. */
    #[Url(except: '')]
    public string $role = '';

    /** A STATUSES key. */
    #[Url(except: '')]
    public string $status = '';

    /** The user "Deactivate" is asked about. */
    public ?int $deactivatingId = null;

    public function mount(): void
    {
        if (session()->has('toast')) {
            Flux::toast(variant: session('toast_variant', 'success'), text: session('toast'));
        }
    }

    public function updated(string $property): void
    {
        if (in_array($property, self::FILTERS, true)) {
            $this->resetPage();
        }
    }

    /** @return LengthAwarePaginator<int, User> active users first, then by name */
    #[Computed]
    public function users(): LengthAwarePaginator
    {
        $search = trim($this->search);

        return User::query()
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%")))
            ->when(isset(User::ROLES[$this->role]), fn ($q) => $q->where('role', $this->role))
            ->when($this->status === 'active', fn ($q) => $q->whereNull('deactivated_at')->whereNotNull('email_verified_at'))
            ->when($this->status === 'invited', fn ($q) => $q->whereNull('deactivated_at')->whereNull('email_verified_at'))
            ->when($this->status === 'deactivated', fn ($q) => $q->whereNotNull('deactivated_at'))
            ->when($this->status === 'dormant', fn ($q) => $q->dormant())
            ->orderByRaw('deactivated_at is not null')
            ->orderBy('name')
            ->paginate(25);
    }

    public function hasFilters(): bool
    {
        return $this->search !== '' || $this->role !== '' || $this->status !== '';
    }

    public function clearFilters(): void
    {
        $this->reset(...self::FILTERS);
        $this->resetPage();
    }

    /** Emails a new link to set their password: a new user who lost the first, or one who forgot theirs. */
    public function sendLink(int $id): void
    {
        $user = User::findOrFail($id);

        if ($user->isDeactivated()) {
            Flux::toast(variant: 'warning', text: "{$user->name} is deactivated. Reactivate them first.");

            return;
        }

        try {
            $user->sendSetPasswordLink(auth()->user(), isNew: $user->isInvited());
        } catch (Throwable $e) {
            report($e);
            Flux::toast(variant: 'danger', text: "Couldn't email {$user->name}: check SKIM's mail settings.");

            return;
        }

        Flux::toast(variant: 'success', text: "Emailed {$user->name} a link to set their password.");
    }

    /** Asks first, with the approval steps they hold and who else holds them (deactivation). */
    public function confirmDeactivate(int $id): void
    {
        $this->deactivatingId = $this->other($id, 'deactivate')->id;
        unset($this->deactivation);

        Flux::modal('deactivate-user')->show();
    }

    /**
     * What deactivating the user asked about leaves behind: each approval step they hold, with who else holds it (none:
     * what reaches it waits until someone is given the step), and whether they are the only CEO.
     *
     * @return array{user: User, steps: list<array{label: string, actions: string, others: list<string>}>, onlyCeo: bool}|null
     */
    #[Computed]
    public function deactivation(): ?array
    {
        $user = $this->deactivatingId ? User::find($this->deactivatingId) : null;

        if (! $user) {
            return null;
        }

        $names = User::pluck('name', 'id');
        $steps = collect(User::approvalStepCover())
            ->filter(fn (array $step) => in_array($user->id, $step['holders'], true))
            ->map(fn (array $step) => [
                'label' => $step['label'],
                'actions' => $step['actions'],
                'others' => collect($step['holders'])->reject(fn (int $id) => $id === $user->id)->map(fn (int $id) => $names[$id])->values()->all(),
            ])->values()->all();

        return [
            'user' => $user,
            'steps' => $steps,
            'onlyCeo' => $user->isCeo() && User::approvers()->count() === 1,
        ];
    }

    /** They can no longer sign in, and are signed out wherever they are; their name stays on what they did. */
    public function deactivate(int $id): void
    {
        $user = $this->other($id, 'deactivate');

        $user->deactivate();
        User::alertApprovalGaps();

        Flux::modal('deactivate-user')->close();
        Flux::toast(text: "{$user->name} is deactivated: they can no longer sign in.");
        $this->reset('deactivatingId');
        unset($this->users, $this->deactivation);
    }

    public function reactivate(int $id): void
    {
        $user = User::findOrFail($id);
        // An end date that has passed would deactivate them again: they get no end until a new one is set.
        $ended = $user->accessHasEnded();
        $user->update(['deactivated_at' => null] + ($ended ? ['access_until' => null] : []));

        Flux::toast(variant: 'success', text: "{$user->name} can sign in again".($ended ? ', with no end date. Edit them to set a new one.' : '.'));
        unset($this->users);
    }

    /** Only a user who has done nothing SKIM records by user (User::hasHistory); anyone else is deactivated instead. */
    public function delete(int $id): void
    {
        $user = $this->other($id, 'delete');

        if ($user->hasHistory()) {
            Flux::toast(variant: 'warning', text: "Can't delete {$user->name}: their name is on approvals in SKIM. Deactivate them instead.");

            return;
        }

        if ($user->avatar_path) {
            Storage::disk('public')->delete($user->avatar_path);
        }

        $user->notifications()->delete();
        $user->delete();
        User::alertApprovalGaps();

        Flux::toast(text: "Deleted {$user->name}.");
        unset($this->users);
    }

    /** Another user: Super Admin never deactivate or delete themselves, so SKIM always has one. */
    private function other(int $id, string $action): User
    {
        $user = User::findOrFail($id);

        abort_if($user->is(auth()->user()), 403, "You can't {$action} yourself.");

        return $user;
    }

    public function render()
    {
        return view('livewire.users.index');
    }
}
