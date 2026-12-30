<?php

namespace App\Livewire\Concerns;

use App\Models\GreenCardReplacement;
use App\Models\OutsourceRenewalWorker;
use App\Models\PermitRenewalWorker;
use App\Models\VdrBatchWorker;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * A page whose renewal workers are ticked a contractor at a time (Record FOMEMA, a new payment request): each contractor's
 * workers are a list of their own, with its own tick-all, as staff often do one contractor's workers at a time (the user,
 * 23 Dec 2026). The ticks are kept by contractor, keyed 'c' and its ID ('c0' for none). A green card replacement is ticked
 * as its worker is.
 */
trait PicksWorkersByContractor
{
    /** @var array<string, list<string>> the renewal worker IDs ticked, by contractor (byContractor() keys) */
    public array $ticks = [];

    /**
     * @param  Collection<int, OutsourceRenewalWorker|PermitRenewalWorker|GreenCardReplacement>  $workers
     * @return array<string, array{name: string, workers: Collection<int, OutsourceRenewalWorker|PermitRenewalWorker|GreenCardReplacement>}> $workers by the contractor they are with now, by name
     */
    protected static function byContractor(Collection $workers): array
    {
        return $workers->groupBy(fn (OutsourceRenewalWorker|PermitRenewalWorker|GreenCardReplacement $w) => 'c'.($w->currentContractor()?->id ?? 0))
            ->map(fn (Collection $group) => ['name' => $group->first()->contractorName(), 'workers' => $group->values()])
            ->sortBy('name')->all();
    }

    /**
     * What starts ticked: every worker of one contractor, or of several with $tickAll; else none, so staff choose the
     * contractor (the user, 23 Dec 2026).
     *
     * @param  array<string, array{name: string, workers: Collection<int, OutsourceRenewalWorker|PermitRenewalWorker|GreenCardReplacement>}>  $groups  byContractor()
     * @return array<string, list<string>>
     */
    protected static function ticksFor(array $groups, bool $tickAll = false): array
    {
        $tickAll = $tickAll || count($groups) === 1;

        return array_map(fn (array $group) => $tickAll ? $group['workers']->pluck('id')->map(fn (int $id) => (string) $id)->all() : [], $groups);
    }

    /** @return list<string> the renewal worker IDs ticked, every contractor's */
    protected function tickedIds(): array
    {
        return collect($this->ticks)->flatten()->map(fn (int|string $id) => (string) $id)->unique()->values()->all();
    }

    /**
     * The rules for the ticks: at least one, each one of $workers still.
     *
     * @param  Collection<int, OutsourceRenewalWorker|PermitRenewalWorker|GreenCardReplacement|VdrBatchWorker>  $workers
     */
    protected function tickRules(Collection $workers): array
    {
        $ticked = $this->tickedIds();

        return [
            'ticks' => ['array', fn (string $attribute, mixed $value, Closure $fail) => $ticked === [] ? $fail('Tick at least one worker.') : null],
            'ticks.*' => ['array'],
            'ticks.*.*' => [Rule::in($workers->pluck('id')->map(fn (int $id) => (string) $id)->all())],
        ];
    }
}
