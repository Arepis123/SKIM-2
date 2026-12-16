<?php

namespace App\Livewire\Renewals;

use App\Models\PermitRenewal;
use App\Models\PermitRenewalWorker;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Renewal > PLKS renewal > Record JIM result (/renewals/{renewal}/jim-result): for each worker of a renewal submitted
 * to JIM, the new permit date, or that JIM did not renew it and why. A renewed permit (and a new passport given in the
 * draft) is saved on the worker's record. Opened once the result is in, it goes back to the renewal page.
 */
#[Layout('layouts.app')]
class RecordJimResult extends Component
{
    public PermitRenewal $renewal;

    /** When the result came back from JIM. */
    public string $actionDate = '';

    /** JIM's ref. no. */
    public string $actionNote = '';

    /** @var array<int, string> per renewal worker ID: "renewed" or "not_renewed" */
    public array $outcomes = [];

    /** @var array<int, string> per renewal worker ID: the new permit's expiry */
    public array $permitExpiry = [];

    /** @var array<int, string> per renewal worker ID: why the permit was not renewed */
    public array $outcomeNotes = [];

    public function mount(PermitRenewal $renewal): void
    {
        $this->renewal = $renewal;

        if ($renewal->status !== 'submitted') {
            $this->redirect(route('renewals.show', $renewal), navigate: true);

            return;
        }

        // Every permit renewed to the date applied for, until staff say otherwise
        $this->actionDate = today()->toDateString();
        foreach ($renewal->workers as $worker) {
            $this->outcomes[$worker->id] = 'renewed';
            $this->permitExpiry[$worker->id] = $worker->new_permit_expires_at->toDateString();
            $this->outcomeNotes[$worker->id] = '';
        }
    }

    public function submit()
    {
        abort_unless($this->renewal->status === 'submitted', 400);
        $workers = $this->renewal->workers;
        $ids = $workers->modelKeys();

        $rules = [
            'actionDate' => ['required', 'date', 'before_or_equal:today', ...($this->renewal->jim_submitted_at ? ['after_or_equal:'.$this->renewal->jim_submitted_at->toDateString()] : [])],
            'actionNote' => ['nullable', 'string', 'max:100'],
            'outcomes' => ['required', 'array', 'required_array_keys:'.implode(',', $ids)],
            'outcomes.*' => ['required', Rule::in(array_keys(PermitRenewalWorker::OUTCOMES))],
        ];
        foreach ($workers as $worker) {
            $renewed = ($this->outcomes[$worker->id] ?? null) === 'renewed';
            $rules["permitExpiry.{$worker->id}"] = $renewed ? ['required', 'date', 'after:'.($worker->permit_expires_at ?? $this->renewal->submitted_at)->toDateString()] : ['nullable'];
            $rules["outcomeNotes.{$worker->id}"] = $renewed ? ['nullable'] : ['required', 'string', 'max:255'];
        }
        $this->validate($rules, [
            'permitExpiry.*.after' => 'The new permit date must be after the last one.',
            'outcomeNotes.*.required' => 'Give the reason JIM did not renew it.',
        ], ['actionDate' => 'date received', 'actionNote' => 'ref. no.', 'permitExpiry.*' => 'new permit date', 'outcomeNotes.*' => 'reason']);

        $results = collect($ids)->mapWithKeys(fn (int $id) => [$id => [
            'renewed' => $this->outcomes[$id] === 'renewed',
            'expires_at' => $this->outcomes[$id] === 'renewed' ? $this->permitExpiry[$id] : null,
            'note' => $this->outcomeNotes[$id] ?? null,
        ]])->all();
        $this->renewal->recordJimResult(auth()->user(), Carbon::parse($this->actionDate), $this->actionNote, $results);

        $renewed = $this->renewal->fresh()->renewed_count;
        session()->flash('toast', "JIM result recorded: {$renewed} of ".count($ids).' '.str('permit')->plural(count($ids)).' renewed. Next: record the CIDB temporary pass.');

        return $this->redirect(route('renewals.show', $this->renewal), navigate: true);
    }

    public function render()
    {
        $this->renewal->load('contractor', 'workers');

        return view('livewire.renewals.record-jim-result')
            ->title('Record JIM result · '.$this->renewal->workorder_no);
    }
}
