<?php

namespace App\Livewire\Renewals;

use App\Models\PermitRenewal;
use App\Models\PermitRenewalWorker;
use App\Models\Worker;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Renewal > PLKS renewal > Record JIM result (/renewals/{renewal}/jim-result): for each worker of the renewal with JIM,
 * the new permit date, that JIM did not renew it and why, or that it is not back yet (they stay with JIM, and the
 * others don't wait for them). A renewed permit (and a new passport given in the draft) is saved on the worker's record.
 * For a permit not renewed, staff choose the worker's substatus and status from now, seeing the permit and passport
 * dates (at first, what they had before the renewal). Opened once a result is in, it goes back to the renewal page.
 */
#[Layout('layouts.app')]
class RecordJimResult extends Component
{
    public PermitRenewal $renewal;

    /** When the result came back from JIM. */
    public string $actionDate = '';

    /** JIM's ref. no. */
    public string $actionNote = '';

    /** What staff record for a worker with JIM: the result, or that it is not back yet. */
    public const CHOICES = ['renewed' => 'Renewed', 'not_renewed' => 'Not renewed', 'pending' => 'Not back yet'];

    /** @var array<int, string> per renewal worker ID with JIM: a CHOICES key */
    public array $outcomes = [];

    /** @var array<int, string> per renewal worker ID: the new permit's expiry */
    public array $permitExpiry = [];

    /** @var array<int, string> per renewal worker ID: why the permit was not renewed */
    public array $outcomeNotes = [];

    /** @var array<int, string> per renewal worker ID still Renewal In-Progress: the substatus from now, if not renewed */
    public array $substatusAfter = [];

    /** @var array<int, string> per renewal worker ID still Renewal In-Progress: the status from now (Worker::STATUSES key) */
    public array $statusAfter = [];

    public function mount(PermitRenewal $renewal): void
    {
        $this->renewal = $renewal;

        if ($this->withJim()->isEmpty()) {
            $this->redirect(route('renewals.show', $renewal), navigate: true);

            return;
        }

        // Every permit renewed to the date applied for, until staff say otherwise
        $this->actionDate = today()->toDateString();
        foreach ($this->withJim() as $worker) {
            $this->outcomes[$worker->id] = 'renewed';
            $this->permitExpiry[$worker->id] = $worker->new_permit_expires_at->toDateString();
            $this->outcomeNotes[$worker->id] = '';

            if ($worker->needsStatusChoice()) {
                $this->substatusAfter[$worker->id] = (string) $worker->substatus_before;
                $this->statusAfter[$worker->id] = $worker->status_before ?? $worker->labourWorker->status;
            }
        }
    }

    /** The status follows the substatus chosen, unless staff change it. */
    public function updatedSubstatusAfter(?string $value, string $key): void
    {
        if ($value) {
            $this->statusAfter[$key] = Worker::statusForSubstatus($value);
        }
    }

    public function submit()
    {
        $workers = $this->withJim()->keyBy('id');
        abort_if($workers->isEmpty(), 400);
        $ids = $workers->keys()->all();
        $recorded = $workers->filter(fn (PermitRenewalWorker $worker) => ($this->outcomes[$worker->id] ?? null) !== 'pending');
        $received = strtotime($this->actionDate) ? Carbon::parse($this->actionDate) : null;
        // JIM's result comes once they were submitted, and their Lanjutan paid
        $submittedOn = $recorded->max('jim_submitted_at');
        $paidOn = $recorded->max('paid_at');
        $earliest = max($submittedOn, $paidOn);
        $latestPermits = [];

        $rules = [
            'actionDate' => ['required', 'date', 'before_or_equal:today', ...($earliest ? ['after_or_equal:'.$earliest->toDateString()] : [])],
            'actionNote' => ['nullable', 'string', 'max:100'],
            'outcomes' => ['required', 'array', 'required_array_keys:'.implode(',', $ids)],
            'outcomes.*' => ['required', Rule::in(array_keys(self::CHOICES))],
        ];
        foreach ($recorded as $worker) {
            $renewed = ($this->outcomes[$worker->id] ?? null) === 'renewed';
            $latestPermits[$worker->id] = Worker::latestPermitExpiry($worker->permit_expires_at, $received);
            $rules["permitExpiry.{$worker->id}"] = $renewed ? ['required', 'date', 'after:'.($worker->permit_expires_at ?? $this->renewal->submitted_at)->toDateString(),
                'before_or_equal:'.$latestPermits[$worker->id]->toDateString()] : ['nullable'];
            $rules["outcomeNotes.{$worker->id}"] = $renewed ? ['nullable'] : ['required', 'string', 'max:255'];
            if (! $renewed && $worker->needsStatusChoice()) {
                $rules["substatusAfter.{$worker->id}"] = ['required', Rule::in($worker->substatusChoices())];
                $rules["statusAfter.{$worker->id}"] = ['required', Rule::in(array_keys(Worker::STATUSES))];
            }
        }
        $this->validate($rules, [
            'actionDate.after_or_equal' => 'The date received must be on or after '.$earliest?->format('d M Y').($earliest == $submittedOn ? ', when they were submitted to FWCMS/JIM.' : ', when the Lanjutan was paid.'),
            'permitExpiry.*.after' => 'The new permit date must be after the last one.',
            ...collect($latestPermits)->mapWithKeys(fn ($latest, int $id) => ["permitExpiry.{$id}.before_or_equal" => 'A work permit lasts a year: at most '.$latest->format('d M Y').'.'])->all(),
            'outcomeNotes.*.required' => 'Give the reason JIM did not renew it.',
            'substatusAfter.*.required' => 'Choose the substatus from now.',
        ], ['actionDate' => 'date received', 'actionNote' => 'ref. no.', 'permitExpiry.*' => 'new permit date', 'outcomeNotes.*' => 'reason',
            'substatusAfter.*' => 'substatus', 'statusAfter.*' => 'status']);

        if ($recorded->isEmpty()) {
            throw ValidationException::withMessages(['outcomes' => 'Record at least one worker\'s result. The others stay with JIM.']);
        }

        $results = $recorded->mapWithKeys(fn (PermitRenewalWorker $worker) => [$worker->id => [
            'renewed' => $this->outcomes[$worker->id] === 'renewed',
            'expires_at' => $this->outcomes[$worker->id] === 'renewed' ? $this->permitExpiry[$worker->id] : null,
            'note' => $this->outcomeNotes[$worker->id] ?? null,
            'substatus' => $this->substatusAfter[$worker->id] ?? null,
            'status' => $this->statusAfter[$worker->id] ?? null,
        ]])->all();
        $this->renewal->recordJimResult(auth()->user(), Carbon::parse($this->actionDate), $this->actionNote, $results);

        $renewed = count(array_filter($results, fn (array $result) => $result['renewed']));
        $waiting = $workers->count() - count($results);
        session()->flash('toast', "JIM result recorded: {$renewed} of ".count($results).' '.str('permit')->plural(count($results)).' renewed.'
            .($waiting ? " {$waiting} still with JIM." : '').($renewed ? ' Next: process the green card (GC/TP).' : ''));

        return $this->redirect(route('renewals.show', $this->renewal), navigate: true);
    }

    /** @return Collection<int, PermitRenewalWorker> the workers with JIM whose Lanjutan is paid, waiting for the result */
    private function withJim(): Collection
    {
        return $this->renewal->workersAtStep('paid');
    }

    public function render()
    {
        $this->renewal->load('contractor', 'workers.labourWorker');

        return view('livewire.renewals.record-jim-result', ['workers' => $this->withJim()])
            ->title('Record JIM Result · '.$this->renewal->workorder_no);
    }
}
