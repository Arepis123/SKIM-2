<?php

namespace App\Livewire\Users;

use App\Livewire\Concerns\SuperAdminOnly;
use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Super Admin > Users > Access overview: every user against the Dashboard, each module (full, view only or none) and
 * the Super Admin menu; then, for those who have any, the approval steps they approve, the status lists they are on and
 * when they are away or stand in for someone, as Configuration > Approvals has them. For management or audit reviews:
 * exported as CSV for Excel, a user a row. Deactivated users are left out unless asked for.
 */
#[Layout('layouts.app')]
#[Title('Access Overview')]
class AccessOverview extends Component
{
    use SuperAdminOnly;

    /** A User::ROLES key, or '' for any. */
    #[Url(except: '')]
    public string $role = '';

    /** Whether deactivated users are listed, and exported, too. */
    #[Url(as: 'deactivated', except: false)]
    public bool $withDeactivated = false;

    /**
     * The grid's columns: the Dashboard, each module, then the Super Admin menu.
     *
     * @return array<string, string>
     */
    public static function columns(): array
    {
        return ['dashboard' => 'Dashboard'] + User::MODULES + ['super-admin' => 'Super Admin'];
    }

    /**
     * Active users first, then by name.
     *
     * @return Collection<int, User>
     */
    #[Computed]
    public function users(): Collection
    {
        return User::query()
            ->when(isset(User::ROLES[$this->role]), fn ($query) => $query->where('role', $this->role))
            ->unless($this->withDeactivated, fn ($query) => $query->whereNull('deactivated_at'))
            ->orderByRaw('deactivated_at is not null')->orderBy('name')
            ->with(User::WITH_DUTIES)->get();
    }

    /** @return Collection<int, User> the users who have any of them */
    #[Computed]
    public function usersWithDuties(): Collection
    {
        return $this->users->filter(fn (User $user) => array_filter($user->dutyNotes()) !== []);
    }

    /** What $user can do in a column: "Full" or "View only" in a module, "Yes" for the Dashboard and Super Admin menu, or "–". */
    public function access(User $user, string $column): string
    {
        return match ($column) {
            'dashboard' => Gate::forUser($user)->allows('management') ? 'Yes' : '–',
            'super-admin' => Gate::forUser($user)->allows('super-admin') ? 'Yes' : '–',
            default => match (true) {
                $user->canEdit($column) => 'Full',
                $user->canOpen($column) => 'View only',
                default => '–',
            },
        };
    }

    /** Active, Invited (no password set yet) or Deactivated, with the day. */
    public function statusLabel(User $user): string
    {
        return match (true) {
            $user->isDeactivated() => 'Deactivated '.$user->deactivated_at->format('d M Y'),
            $user->isInvited() => 'Invited',
            default => 'Active',
        };
    }

    /**
     * Both tables as shown, a user a row, with their position, status, end date and last sign-in, as CSV for Excel;
     * logged with the role and whether deactivated users were in it.
     */
    public function export(): StreamedResponse
    {
        $users = $this->users;
        $shown = array_filter([isset(User::ROLES[$this->role]) ? User::ROLES[$this->role]['label'].' only' : null, $this->withDeactivated ? 'with deactivated users' : null]);
        ActivityLog::recordAction('exported', "Access overview: {$users->count()} ".str('user')->plural($users->count()).' (CSV)'.($shown ? ', '.implode(', ', $shown) : ''), module: 'users');

        return response()->streamDownload(function () use ($users) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // so Excel opens it as UTF-8
            fputcsv($out, ['Name', 'Email', 'Position', 'Role', ...array_values(self::columns()), 'Approves', 'Status lists', 'Stand-ins', 'Status', 'Access until', 'Last signed in'], escape: '');
            foreach ($users as $user) {
                fputcsv($out, [
                    $user->name, $user->email, $user->rankLabel(), $user->roleLabel(),
                    ...array_map(fn (string $column) => $this->access($user, $column), array_keys(self::columns())),
                    ...array_map(fn (array $lines) => implode('; ', $lines), array_values($user->dutyNotes())),
                    $this->statusLabel($user), $user->access_until?->format('Y-m-d'), $user->last_signed_in_at?->format('Y-m-d H:i'),
                ], escape: '');
            }
            fclose($out);
        }, 'skim-access-'.today()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv']);
    }

    public function render()
    {
        return view('livewire.users.access-overview');
    }
}
