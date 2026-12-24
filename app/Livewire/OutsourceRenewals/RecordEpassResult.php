<?php

namespace App\Livewire\OutsourceRenewals;

use App\Models\OutsourceRenewal;
use App\Models\OutsourceRenewalWorker;
use App\Models\Worker;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Renewal > Outsource renewal > Record ePass result (/outsource-renewals/{renewal}/epass): for each worker whose
 * Lanjutan is paid, the new permit date on the ePass, that Immigration did not renew it and why, or that it is not in
 * yet (the others don't wait). A renewed permit (and a new passport given in the draft) is saved on the worker's record.
 * For a permit not renewed, staff choose the worker's substatus and status from now.
 */
#[Layout('layouts.app')]
class RecordEpassResult extends Component
{
    public OutsourceRenewal $renewal;

    public string $actionDate = '';

    /** What staff record for a worker: the result, or that it is not in yet. */
    public const CHOICES = ['renewed' => 'Renewed', 'not_renewed' => 'Not renewed', 'pending' => 'Not in yet'];

    /** @var array<int, string> per renewal worker ID: a CHOICES key */
    public array $outcomes = [];

    /** @var array<int, string> per renewal worker ID: the new permit's expiry */
    public array $permitExpiry = [];

    /** @var array<int, string> per renewal worker ID: why the permit was not renewed */
    public array $outcomeNotes = [];

    /** @var array<int, string> per renewal worker ID still Renewal In-Progress: the substatus from now, if not renewed */
    public array $substatusAfter = [];

    /** @var array<int, string> per renewal worker ID still Renewal In-Progress: the status from now */
    public array $statusAfter = [];

    public function mount(OutsourceRenewal $renewal): void
    {
        $this->renewal = $renewal;

        if ($this->paid()->isEmpty()) {
            $this->redirect(route('outsource-renewals.show', $renewal), navigate: true);

            return;
        }

        $this->actionDate = today()->toDateString();
        foreach ($this->paid() as $worker) {
            $this->outcomes[$worker->id] = 'renewed';
            $this->permitExpiry[$worker->id] = $worker->new_permit_expires_at->toDateString();
            $this->outcomeNotes[$worker->id] = '';

            if ($worker->needsStatusChoice()) {
                $this->substatusAfter[$worker->id] = (string) $worker->substatus_before;
                $this->statusAfter[$worker->id] = $worker->status_before ?? $worker->labourWorker->status;
            }
        }
    }

    public function updatedSubstatusAfter(?string $value, string $key): void
    {
        if ($value) {
            $this->statusAfter[$key] = Worker::statusForSubstatus($value);
        }
    }

    public function submit()
    {
        $workers = $this->paid()->keyBy('id');
        abort_if($workers->isEmpty(), 400);
        $ids = $workers->keys()->all();
        $recorded = $workers->filter(fn (OutsourceRenewalWorker $worker) => ($this->outcomes[$worker->id] ?? null) !== 'pending');
        $received = strtotime($this->actionDate) ? Carbon::parse($this->actionDate) : null;
        $paidOn = $recorded->max('paid_at');
        $latestPermits = [];

        $rules = [
            'actionDate' => ['required', 'date', 'before_or_equal:today', ...($paidOn ? ['after_or_equal:'.$paidOn->toDateString()] : [])],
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
            'actionDate.after_or_equal' => 'The date must be on or after '.$paidOn?->format('d M Y').', when the Lanjutan was paid.',
            'permitExpiry.*.after' => 'The new permit date must be after the last one.',
            ...collect($latestPermits)->mapWithKeys(fn ($latest, int $id) => ["permitExpiry.{$id}.before_or_equal" => 'A work permit lasts a year: at most '.$latest->format('d M Y').'.'])->all(),
            'outcomeNotes.*.required' => 'Give the reason it was not renewed.',
            'substatusAfter.*.required' => 'Choose the substatus from now.',
        ], ['actionDate' => 'date', 'permitExpiry.*' => 'new permit date', 'outcomeNotes.*' => 'reason', 'substatusAfter.*' => 'substatus', 'statusAfter.*' => 'status']);

        if ($recorded->isEmpty()) {
            throw ValidationException::withMessages(['outcomes' => 'Record at least one worker\'s result. The others wait.']);
        }

        $results = $recorded->mapWithKeys(fn (OutsourceRenewalWorker $worker) => [$worker->id => [
            'renewed' => $this->outcomes[$worker->id] === 'renewed',
            'expires_at' => $this->outcomes[$worker->id] === 'renewed' ? $this->permitExpiry[$worker->id] : null,
            'note' => $this->outcomeNotes[$worker->id] ?? null,
            'substatus' => $this->substatusAfter[$worker->id] ?? null,
            'status' => $this->statusAfter[$worker->id] ?? null,
        ]])->all();
        $this->renewal->recordEpassResult(auth()->user(), Carbon::parse($this->actionDate), $results);

        $renewed = count(array_filter($results, fn (array $result) => $result['renewed']));
        $waiting = $workers->count() - count($results);
        session()->flash('toast', "ePass result recorded: {$renewed} of ".count($results).' '.str('permit')->plural(count($results)).' renewed.'
            .($waiting ? " {$waiting} not in yet." : '').($renewed ? ' Next: record the CIDB temporary pass.' : ''));

        return $this->redirect(route('outsource-renewals.show', $this->renewal), navigate: true);
    }

    /** @return Collection<int, OutsourceRenewalWorker> the workers whose Lanjutan is paid, waiting for the ePass */
    private function paid(): Collection
    {
        return $this->renewal->workers->where('stage', 'paid')->values();
    }

    public function render()
    {
        $this->renewal->load('workers.labourWorker');

        return view('livewire.outsource-renewals.record-epass-result', ['workers' => $this->paid()])
            ->title('Record ePass Result · '.$this->renewal->workorder_no);
    }
}
