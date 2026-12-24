<?php

namespace App\Livewire\ActivityLogs;

use App\Livewire\Concerns\SuperAdminOnly;
use App\Models\ActivityLog;
use App\Models\User;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Super Admin > Activity Logs: who added, changed or deleted what in SKIM, with each field before and after, and every
 * export, document opened or downloaded and email sent, newest first. Filtered by who (a user, every Super Admin, SKIM
 * on its own, or commands run on the server), the module, what was done, the kind of record (of that module, once one
 * is picked) and the days, or searched by the record's name or number; or every entry on one record and its parts
 * (about), from an entry's side panel. Each user's page links here for theirs.
 * Kept ActivityLog::KEEP_YEARS; a Super Admin's entries and a server command's are kept for good.
 */
#[Layout('layouts.app')]
#[Title('Activity Logs')]
class Index extends Component
{
    use SuperAdminOnly;
    use WithPagination;

    /** The "who" filter's value for what SKIM did by itself. */
    public const BY_SKIM = 'skim';

    /** The "who" filter's value for what any Super Admin did. */
    public const BY_SUPER_ADMINS = 'super-admins';

    /** The "who" filter's value for what commands run on the server did (ActivityLog::SERVER). */
    public const BY_SERVER = 'server';

    private const FILTERS = ['search', 'user', 'module', 'action', 'type', 'range', 'about'];

    /** The record's name or number, the user's name, or what was exported, opened, downloaded or emailed. */
    #[Url(except: '')]
    public string $search = '';

    /** A user's id, BY_SUPER_ADMINS, BY_SKIM or BY_SERVER. */
    #[Url(except: '')]
    public string $user = '';

    /** An ActivityLog::MODULE_LABELS key. */
    #[Url(except: '')]
    public string $module = '';

    /** An ActivityLog::ACTIONS key. */
    #[Url(except: '')]
    public string $action = '';

    /** A kind of record, as stored (subject_type). */
    #[Url(except: '')]
    public string $type = '';

    /**
     * One record and what is part of it (its approval request, steps, done marks, tracking log), as "type:id"
     * ("vdr_batch:42"): from an entry's "All entries on …" link.
     */
    #[Url(except: '')]
    public string $about = '';

    /** @var array{start?: ?string, end?: ?string}|null The days, from the date picker: null once it is cleared. */
    #[Url(except: null)]
    public ?array $range = null;

    /** The entry whose changes are shown in the side panel. */
    public ?int $viewingId = null;

    public function updated(string $property): void
    {
        if (in_array(str($property)->before('.')->toString(), self::FILTERS, true)) {
            $this->resetPage();
        }

        // Another module has other kinds of record
        if ($property === 'module') {
            $this->reset('type');
        }
    }

    /** @return LengthAwarePaginator<int, ActivityLog> newest first */
    #[Computed]
    public function logs(): LengthAwarePaginator
    {
        return $this->filtered()->latest('occurred_at')->latest('id')->paginate(50);
    }

    /** @return Builder<ActivityLog> */
    private function filtered(): Builder
    {
        $search = trim($this->search);
        [$from, $to] = $this->days();
        [$aboutType, $aboutId] = $this->aboutRecord();

        return ActivityLog::query()
            ->when($aboutType !== null, fn ($q) => $q->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('subject_type', $aboutType)->where('subject_id', $aboutId))
                ->orWhere(fn ($q) => $q->where('parent_type', $aboutType)->where('parent_id', $aboutId))))
            ->when($this->user === self::BY_SKIM, fn ($q) => $q->whereNull('user_id')->where('user_name', ActivityLog::SKIM))
            ->when($this->user === self::BY_SUPER_ADMINS, fn ($q) => $q->where('by_super_admin', true))
            ->when($this->user === self::BY_SERVER, fn ($q) => $q->byServerCommand())
            ->when(ctype_digit($this->user), fn ($q) => $q->where('user_id', (int) $this->user))
            ->when(isset(ActivityLog::MODULE_LABELS[$this->module]), fn ($q) => $q->where('module', $this->module))
            ->when(isset(ActivityLog::ACTIONS[$this->action]), fn ($q) => $q->where('action', $this->action))
            ->when($this->type !== '', fn ($q) => $q->where('subject_type', $this->type))
            ->when($from, fn ($q) => $q->where('occurred_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('occurred_at', '<', $to->addDay()))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('subject_name', 'like', "%{$search}%")
                ->orWhere('description', 'like', "%{$search}%")
                ->orWhere('user_name', 'like', "%{$search}%")
                ->orWhere('on_behalf_of_name', 'like', "%{$search}%")));
    }

    /**
     * The record of the "about" filter, as [type, id], or [null, null] for none (or anything not "type:id").
     *
     * @return array{0: ?string, 1: ?int}
     */
    private function aboutRecord(): array
    {
        $type = str($this->about)->beforeLast(':')->toString();
        $id = str($this->about)->afterLast(':')->toString();

        return $type !== '' && $type !== $this->about && ctype_digit($id) ? [$type, (int) $id] : [null, null];
    }

    /** The record of the "about" filter in words ("VDR batch 569"), from its latest entry. */
    #[Computed]
    public function aboutLabel(): ?string
    {
        return $this->aboutRecord()[0] === null ? null : $this->filtered()->latest('id')->first()?->aboutLabel();
    }

    /**
     * The picked days, ignoring anything that isn't a date.
     *
     * @return array{0: ?CarbonImmutable, 1: ?CarbonImmutable}
     */
    private function days(): array
    {
        $day = fn (mixed $value): ?CarbonImmutable => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)
            ? CarbonImmutable::createFromFormat('!Y-m-d', $value)
            : null;

        return [$day($this->range['start'] ?? null), $day($this->range['end'] ?? null)];
    }

    /** @return array<int, string> each entry's record page, by entry id */
    #[Computed]
    public function pages(): array
    {
        return ActivityLog::pagesFor($this->logs->items());
    }

    /** @return Collection<int, User> everyone, deactivated too, for the "who" filter */
    #[Computed]
    public function users(): Collection
    {
        return User::orderBy('name')->get(['id', 'name']);
    }

    /** @return array<string, string> the kinds of record in the log, of the module picked if one, by label */
    #[Computed]
    public function types(): array
    {
        return ActivityLog::query()->whereNotNull('subject_type')
            ->when(isset(ActivityLog::MODULE_LABELS[$this->module]), fn ($q) => $q->where('module', $this->module))
            ->distinct()->pluck('subject_type')
            ->mapWithKeys(fn (string $type) => [$type => ActivityLog::typeLabel($type)])
            ->sort()
            ->all();
    }

    #[Computed]
    public function viewing(): ?ActivityLog
    {
        return $this->viewingId ? ActivityLog::find($this->viewingId) : null;
    }

    /** Opens the side panel with what an entry changed. */
    public function view(int $id): void
    {
        $this->viewingId = ActivityLog::findOrFail($id)->id;
        unset($this->viewing);

        Flux::modal('activity-details')->show();
    }

    public function hasFilters(): bool
    {
        return $this->search !== '' || $this->user !== '' || $this->module !== '' || $this->action !== '' || $this->type !== '' || $this->about !== '' || filled($this->range['start'] ?? null) || filled($this->range['end'] ?? null);
    }

    public function clearFilters(): void
    {
        $this->reset(...self::FILTERS);
        $this->resetPage();
    }

    public function render()
    {
        return view('livewire.activity-logs.index');
    }
}
