<?php

namespace App\Livewire\Concerns;

use App\Models\ApprovalDelegation;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;

/**
 * The form that sets a period an approver is away and who stands in for them, in Settings > Away (their own) and in
 * Configuration > Stand-Ins (any approver's). The rules are ApprovalDelegation's, the same for both.
 */
trait SetsStandIns
{
    /** The user picked to stand in: an id, as the select gives it. */
    public string $standIn = '';

    /** @var array{start?: ?string, end?: ?string}|null The first and the last day away; null once cleared. */
    public ?array $dates = null;

    public string $reason = '';

    /** Who is away. */
    abstract protected function away(): ?User;

    /**
     * Who could stand in, until the last day picked.
     *
     * @return Collection<int, User>
     */
    #[Computed]
    public function standIns(): Collection
    {
        $away = $this->away();

        return $away ? ApprovalDelegation::eligibleFor($away, $this->day('end')) : new Collection;
    }

    /** Who can stand in, in words: "Active Staff and Management who open Labour and Contractor". */
    public function standInRule(): string
    {
        $away = $this->away();
        $modules = collect($away ? ApprovalDelegation::modulesOf($away) : [])->map(fn (string $module) => User::MODULES[$module]);

        return ($away?->rank === 'ceo' ? 'Those whose position is General Manager' : 'Active Staff and Management')
            .($modules->isNotEmpty() ? ' who open '.$modules->join(', ', ' and ') : '').'. Viewing only is enough.';
    }

    /** Saves the period from the form: a problem with the dates or the stand-in is an error on its field. */
    protected function setPeriod(User $away): ApprovalDelegation
    {
        $this->reason = Str::squish($this->reason);
        $this->validate([
            'dates' => [function (string $attribute, mixed $value, Closure $fail): void {
                if (! $this->day('start') || ! $this->day('end')) {
                    $fail('Pick the first and the last day.');
                }
            }],
            'standIn' => ['required'],
            'reason' => ['required', 'string', 'max:255'],
        ], [
            'standIn.required' => 'Pick who stands in.',
            'reason.required' => 'Give the reason, e.g. Annual leave.',
        ]);

        return ApprovalDelegation::set($away, User::findOrFail((int) $this->standIn), $this->day('start'), $this->day('end'), $this->reason, auth()->user());
    }

    /** The first ("start") or last ("end") day picked, or null: none, or not a day. */
    private function day(string $which): ?Carbon
    {
        $day = $this->dates[$which] ?? null;

        return is_string($day) && Carbon::hasFormat($day, 'Y-m-d') ? Carbon::createFromFormat('!Y-m-d', $day) : null;
    }

    public function resetForm(): void
    {
        $this->reset('standIn', 'dates', 'reason');
        $this->resetValidation();
        unset($this->standIns);
    }
}
