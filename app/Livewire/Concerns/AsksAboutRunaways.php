<?php

namespace App\Livewire\Concerns;

use App\Models\OutsourceRenewal;
use App\Models\PermitRenewal;
use App\Models\RunawayCheck;
use App\Models\Worker;
use Closure;
use Flux\Flux;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;

/**
 * A renewal page asking contractors about their runaway workers (App\Models\Concerns\AsksAboutRunaways): in the step
 * that tells them the ePass is ready, where an answer given there and then is recorded too, and later in Record answers.
 * Its runaway workers card and the callout for answers still awaited are in livewire.renewals.partials. The page has the
 * actionDate, progressStage and progressIds of its steps, and dateRules() and done().
 */
trait AsksAboutRunaways
{
    /** @var array<int, string> the runaway workers still to ask about: worker ID => RunawayCheck::ANSWERS key, or '' for no answer yet */
    public array $runawayAnswers = [];

    abstract protected function runawayRenewal(): PermitRenewal|OutsourceRenewal;

    /**
     * The contractors the form open asks about their runaway workers; null for every one the renewal asks.
     *
     * @return list<int>|null
     */
    protected function askingContractorIds(): ?array
    {
        return null;
    }

    /**
     * The runaway workers of the contractors the form open asks, each with the last time it was asked about them.
     *
     * @return Collection<int, Worker>
     */
    #[Computed]
    public function runaways(): Collection
    {
        return $this->runawayRenewal()->contractorRunaways($this->askingContractorIds());
    }

    /**
     * Of those, the ones still to ask about: all but those their contractor said are no longer with it.
     *
     * @return Collection<int, Worker>
     */
    #[Computed]
    public function runawaysToAsk(): Collection
    {
        return $this->runaways->reject(fn (Worker $worker) => $worker->latestRunawayCheck?->answer === 'left_contractor')->values();
    }

    /**
     * The runaway workers card: every runaway worker of the contractors the renewal asks, with their latest check, then
     * each asked about in this renewal who is no longer Runaway (set back to Hired, their permit cancelled, or back on a
     * new record), with this renewal's check.
     *
     * @return Collection<int, array{worker: Worker, check: ?RunawayCheck, runaway: bool}>
     */
    #[Computed]
    public function runawayRows(): Collection
    {
        $renewal = $this->runawayRenewal();
        if (! $renewal->asksAboutRunaways()) {
            return collect();
        }

        $runaways = $renewal->contractorRunaways();
        $since = $renewal->runawayChecks()->with('worker.contractor')->get()
            ->reject(fn (RunawayCheck $check) => $runaways->contains('id', $check->worker_id))
            ->keyBy('worker_id')
            ->map(fn (RunawayCheck $check) => ['worker' => $check->worker, 'check' => $check, 'runaway' => false]);

        return $runaways->map(fn (Worker $worker) => ['worker' => $worker, 'check' => $worker->latestRunawayCheck, 'runaway' => true])->concat($since->values());
    }

    /**
     * The runaway workers whose contractor was asked about them and hasn't answered yet.
     *
     * @return Collection<int, Worker>
     */
    #[Computed]
    public function awaitingRunaways(): Collection
    {
        return $this->runawayRows->where('runaway', true)->pluck('worker')
            ->filter(fn (Worker $worker) => $worker->latestRunawayCheck && ! $worker->latestRunawayCheck->isAnswered())
            ->values();
    }

    /** The contractors' answers about their runaway workers, once they give them. */
    public function startRunawayAnswers(): void
    {
        $this->reset('progressStage', 'progressIds');
        abort_unless($this->runawayRenewal()->asksAboutRunaways() && $this->runawaysToAsk->isNotEmpty(), 400);

        $this->resetValidation();
        $this->runawayAnswers = $this->runawaysToAsk->mapWithKeys(fn (Worker $worker) => [$worker->id => ''])->all();
        $this->actionDate = today()->toDateString();
        Flux::modal('runaway-answers')->show();
    }

    public function saveRunawayAnswers(): void
    {
        abort_unless($this->runawayRenewal()->asksAboutRunaways(), 400);
        $this->validate(['actionDate' => $this->dateRules(null), ...$this->runawayRules()], [], ['actionDate' => 'date answered', 'runawayAnswers.*' => 'answer']);
        $answers = $this->runawayAnswersGiven();
        if (array_filter($answers) === []) {
            $this->addError('runawayAnswers', 'Choose at least one answer. The others wait for theirs.');

            return;
        }

        $this->runawayRenewal()->recordRunawayAnswers(auth()->user(), Carbon::parse($this->actionDate), $answers, asking: false);
        $this->done('runaway-answers', trim($this->runawayNote($answers, asking: false)));
    }

    /** In the step that tells the contractors the ePass is ready: every one of their runaway workers, no answer yet. */
    protected function startAskingAboutRunaways(): void
    {
        $this->runawayAnswers = $this->runawaysToAsk->mapWithKeys(fn (Worker $worker) => [$worker->id => $this->runawayAnswers[$worker->id] ?? ''])->all();
    }

    /**
     * An answer for each, or none yet. Still with their contractor makes a worker active again, which someone who came
     * back through VDR on a new record can't be.
     *
     * @return array<string, list<mixed>>
     */
    protected function runawayRules(): array
    {
        return [
            'runawayAnswers' => ['array', function (string $attribute, mixed $answers, Closure $fail): void {
                foreach ($this->runawaysToAsk as $worker) {
                    if (($answers[$worker->id] ?? '') === 'with_contractor' && ($problem = $worker->substatusChangeProblem('Hired'))) {
                        $fail("{$worker->name}: ".lcfirst($problem));
                    }
                }
            }],
            'runawayAnswers.*' => ['nullable', Rule::in(array_keys(RunawayCheck::ANSWERS))],
        ];
    }

    /**
     * The answers for the runaway workers still to ask about ('' for none yet): one asked about since by someone else is
     * left out.
     *
     * @return array<int, string>
     */
    protected function runawayAnswersGiven(): array
    {
        return collect($this->runawayAnswers)->only($this->runawaysToAsk->modelKeys())->map(fn (?string $answer) => (string) $answer)->all();
    }

    /**
     * " Asked about 2 runaway workers: 1 set back to Hired, 1 with the Cancel Permit due."
     *
     * @param  array<int, string>  $answers
     */
    protected function runawayNote(array $answers, bool $asking): string
    {
        $answered = array_count_values(array_filter($answers));
        $parts = array_filter([
            ($still = $answered['with_contractor'] ?? 0) ? "{$still} set back to Hired" : null,
            ($gone = $answered['left_contractor'] ?? 0) ? "{$gone} with the Cancel Permit due" : null,
        ]);

        return match (true) {
            $asking && $answers !== [] => ' Asked about '.count($answers).' runaway '.str('worker')->plural(count($answers)).($parts ? ': '.implode(', ', $parts) : '').'.',
            ! $asking && $parts !== [] => ' Runaway workers: '.implode(', ', $parts).'.',
            default => '',
        };
    }

    /** After a step: the runaway workers and their checks are looked up again. */
    protected function forgetRunaways(): void
    {
        unset($this->runaways, $this->runawaysToAsk, $this->runawayRows, $this->awaitingRunaways);
    }
}
