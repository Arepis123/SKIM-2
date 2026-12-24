<?php

namespace App\Livewire\Configuration;

use App\Livewire\Concerns\SuperAdminOnly;
use App\Models\ActivityLog;
use App\Models\StatusListMember;
use App\Models\User;
use App\Support\StatusLists as Lists;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * Configuration > Approvals > Status Lists: who may tick each status with a list (App\Support\StatusLists), such as
 * Received and Processed on a VDR batch. Super Admin add Staff or Management who may change the module, and take
 * anyone off. Super Admins may always tick them. Each change is in the Activity Logs, on the user.
 */
class StatusLists extends Component
{
    use SuperAdminOnly;

    /** @var array<string, array<string, string>> The user picked to add, by list ("vdr.received": adding.vdr.received). */
    public array $adding = [];

    /**
     * Each list's members, by name, by list.
     *
     * @return array<string, Collection<int, StatusListMember>>
     */
    #[Computed]
    public function members(): array
    {
        $members = StatusListMember::with('user')->get()->sortBy(fn (StatusListMember $member) => $member->user->name)->groupBy('list_key');

        return array_map(fn (string $key) => $members->get($key, new Collection), array_combine(array_keys(Lists::LISTS), array_keys(Lists::LISTS)));
    }

    /**
     * The users who could be added to each list: active Staff and Management who may change its module, not on it.
     *
     * @return array<string, Collection<int, User>>
     */
    #[Computed]
    public function candidates(): array
    {
        $users = User::active()->whereIn('role', [User::ROLE_STAFF, User::ROLE_MANAGEMENT])->orderBy('name')->get();
        $candidates = [];

        foreach (Lists::LISTS as $key => $list) {
            $on = $this->members[$key]->pluck('user_id')->all();
            $candidates[$key] = $users->filter(fn (User $user) => $user->canTickIn($list['module']) && ! in_array($user->id, $on, true))->values();
        }

        return $candidates;
    }

    public function add(string $key): void
    {
        abort_unless(isset(Lists::LISTS[$key]), 404);
        $this->resetErrorBag("adding.{$key}");
        $user = User::find((int) data_get($this->adding, $key));
        $module = Lists::LISTS[$key]['module'];

        if (! $user || ! in_array($user->role, [User::ROLE_STAFF, User::ROLE_MANAGEMENT], true) || ! $user->canTickIn($module)) {
            throw ValidationException::withMessages(["adding.{$key}" => 'Pick a Staff or Management user who may change '.User::MODULES[$module].'.']);
        }

        $added = ActivityLog::withoutRecording(fn () => StatusListMember::firstOrCreate(['list_key' => $key, 'user_id' => $user->id], ['added_by_id' => auth()->id()]));

        if ($added->wasRecentlyCreated) {
            ActivityLog::recordAction('created', 'Added to the '.Lists::label($key).' list', $user, 'configuration');
        }

        data_forget($this->adding, $key);
        unset($this->members, $this->candidates);
        Flux::toast(variant: 'success', text: "{$user->name} can now tick ".Lists::LISTS[$key]['label'].'.');
    }

    public function remove(string $key, int $userId): void
    {
        abort_unless(isset(Lists::LISTS[$key]), 404);
        $member = StatusListMember::with('user')->where('list_key', $key)->where('user_id', $userId)->firstOrFail();

        ActivityLog::withoutRecording(fn () => $member->delete());
        ActivityLog::recordAction('deleted', 'Removed from the '.Lists::label($key).' list', $member->user, 'configuration');
        User::alertApprovalGaps();

        unset($this->members, $this->candidates);
        Flux::toast(text: "{$member->user->name} no longer ticks ".Lists::LISTS[$key]['label'].'.');
    }

    public function render()
    {
        return view('livewire.configuration.status-lists');
    }
}
