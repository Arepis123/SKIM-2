<?php

namespace App\Models\Concerns;

use App\Models\ActivityLog;
use App\Models\RunawayCheck;
use App\Models\User;
use App\Models\Worker;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A renewal that asks contractors whether their runaway workers are still with them (RunawayCheck), when their renewed
 * workers' ePass is ready: the PLKS renewal asks its contractor, the outsource renewal its workers' contractors (the
 * user, 23 Dec 2026). The class says which contractors it asks (runawayContractorIds()), which column of runaway_checks
 * is its own, and logs on its tracking log (logEvent(), as ProcessedThenApproved).
 */
trait AsksAboutRunaways
{
    /** Its column on runaway_checks. */
    abstract protected function runawayCheckColumn(): string;

    /**
     * The contractors it asks about their runaway workers: from the first ePass ready for some of their workers.
     *
     * @return list<int>
     */
    abstract public function runawayContractorIds(): array;

    abstract protected function logEvent(string $remarks, string $by): void;

    /** The runaway workers asked about in this renewal, and the answers. */
    public function runawayChecks(): HasMany
    {
        return $this->hasMany(RunawayCheck::class, $this->runawayCheckColumn())->orderBy('id');
    }

    public function asksAboutRunaways(): bool
    {
        return $this->runawayContractorIds() !== [];
    }

    /**
     * The workers of $contractorIds (by default, every contractor it asks) who are Runaway in SKIM, by name, each with
     * their contractor and the last time it was asked about them. Not the old record of one who came back to that
     * contractor through VDR: its answer is about their latest one (Worker::cameBackAs()).
     *
     * @param  list<int>|null  $contractorIds
     * @return Collection<int, Worker>
     */
    public function contractorRunaways(?array $contractorIds = null): Collection
    {
        return Worker::whereIn('contractor_id', $contractorIds ?? $this->runawayContractorIds())->where('substatus', Worker::RUNAWAY_SUBSTATUS)
            ->with('latestRunawayCheck', 'contractor', 'cameBackAs')->orderBy('name')->get()
            ->reject(fn (Worker $worker) => $worker->cameBackAs?->contractor_id === $worker->contractor_id)->values();
    }

    /**
     * Whether each runaway worker of $contractorIds (by default, every contractor it asks) is still with their
     * contractor, as it answered ($answers: worker ID => RunawayCheck::ANSWERS key, or '' for no answer yet), on $on.
     * When $asking (the ePass just got ready), each one still to ask (none said no longer with it) is asked, awaiting the
     * answer. Still with it: the worker is Hired again. No longer with it: the Cancel Permit is due, in Labour > Change
     * Status. Each answer is logged on the worker. No contractors and no answers: nothing to do (every worker ticked is
     * back with CLAB, say).
     *
     * @param  array<int|string, string>  $answers
     * @param  list<int>|null  $contractorIds
     */
    public function recordRunawayAnswers(User $by, CarbonInterface $on, array $answers, bool $asking, ?array $contractorIds = null): void
    {
        $contractorIds ??= $this->runawayContractorIds();
        if ($contractorIds === [] && $answers === []) {
            return;
        }
        abort_unless($this->asksAboutRunaways() && array_diff($contractorIds, $this->runawayContractorIds()) === [], 400);
        $toAsk = $this->contractorRunaways($contractorIds)->keyBy('id')
            ->reject(fn (Worker $worker) => $worker->latestRunawayCheck?->answer === 'left_contractor');
        abort_unless(collect($answers)->every(fn (string $answer, int|string $id) => $toAsk->has($id) && ($answer === '' || isset(RunawayCheck::ANSWERS[$answer]))), 400);
        $answered = array_filter($answers);

        DB::transaction(function () use ($by, $on, $asking, $toAsk, $answered) {
            $asked = collect();
            foreach ($asking ? $toAsk : $toAsk->intersectByKeys($answered) as $id => $worker) {
                $check = $worker->latestRunawayCheck;
                if (! $check || $check->isAnswered()) {
                    $check = $worker->runawayChecks()->create([
                        'contractor_id' => $worker->contractor_id, $this->runawayCheckColumn() => $this->id, 'asked_on' => $on, 'asked_by' => $by->name,
                    ]);
                    $asked->push($worker);
                }

                if ($answer = $answered[$id] ?? null) {
                    $check->update(['answer' => $answer, 'answered_on' => $on, 'answered_by' => $by->name]);
                    $label = RunawayCheck::ANSWERS[$answer]['label'];
                    ActivityLog::recordFieldChange($worker, 'runaway_check', null, "{$worker->contractor->name}: {$label} ({$on->format('d M Y')})");

                    if ($answer === 'with_contractor') {
                        $worker->changeSubstatus('Hired', "{$worker->contractor->name} said the worker is still with them ({$this->approvalName()}).", $by->name);
                    }
                }
            }

            $names = fn (Collection $workers) => $workers->map(fn (Worker $worker) => "{$worker->name} ({$worker->passport_no})")->join(', ', ' and ');
            $contractors = $asked->pluck('contractor.name')->unique();
            $still = $toAsk->intersectByKeys(array_filter($answered, fn (string $answer) => $answer === 'with_contractor'));
            $gone = $toAsk->intersectByKeys(array_filter($answered, fn (string $answer) => $answer === 'left_contractor'));
            $events = array_filter([
                $asking && $asked->isNotEmpty() ? 'Asked '.$contractors->join(', ', ' and ').' about '.($contractors->count() === 1 ? 'its' : 'their')." runaway workers: {$names($asked)}." : null,
                $still->isNotEmpty() ? "Still with their contractor, set back to Hired: {$names($still)}." : null,
                $gone->isNotEmpty() ? "No longer with their contractor: {$names($gone)}. Cancel Permit due once the police report and fee are in." : null,
            ]);
            if ($events !== []) {
                $this->logEvent(implode(' ', $events), $by->name);
            }
        });
    }
}
