<?php

namespace App\Livewire\Vdr\Batches;

use App\Livewire\Concerns\OpensFromBatch;
use App\Models\VdrBatch;
use App\Models\VdrQuota;
use App\Models\Worker;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * VDR > Batch > a stage with an entry for every worker (/vdr/batches/{batch}/record/{stage}): submitting to FWCMS
 * under a CLAB quota with each worker's FWCMS reference, the Calling Visa with each worker's CV receipt, or the work
 * permit (PLKS) of each worker submitted to JIM. Workers may share an FWCMS reference or a CV receipt, which copyDown() fills
 * in; a permit no. is one worker's own. Calling Visas and PLKS come worker by worker: those left blank are
 * not here yet, and are listed here again next time. The batch's other stages are recorded on its page
 * (VdrBatch::NEXT_ACTIONS). Opened once no worker waits for the stage, it goes back to the batch page.
 */
class RecordStage extends Component
{
    use OpensFromBatch;

    /** Stage => its wording. */
    public const STAGES = [
        'fwcms' => [
            'title' => 'Submit to FWCMS', 'button' => 'Submit to FWCMS', 'icon' => 'send',
            'heading' => 'Submission', 'date' => 'Submission date', 'entry' => 'FWCMS reference', 'placeholder' => 'e.g. BPA/FWCMS/RDAW1152531507',
        ],
        'calling-visa' => [
            'title' => 'Record Calling Visa', 'button' => 'Record Calling Visa', 'icon' => 'stamp',
            'heading' => 'Calling Visa', 'date' => 'Printed on', 'entry' => 'CV receipt', 'placeholder' => 'e.g. 260272926G',
        ],
        'plks' => [
            'title' => 'Record PLKS', 'button' => 'Record PLKS', 'icon' => 'id-card',
            'heading' => 'Work permits (PLKS)', 'date' => 'Received from JIM on', 'entry' => 'Permit no.', 'placeholder' => 'e.g. EP900516228180525F09',
        ],
    ];

    public VdrBatch $batch;

    #[Locked]
    public string $stage = '';

    /** When it happened, for every entry filled in: submitted, Calling Visas printed, or PLKS received from JIM. */
    public string $actionDate = '';

    /** @var array<int, string> per batch worker ID: their FWCMS reference, CV receipt or permit no. */
    public array $entries = [];

    /** @var array<int, string> per batch worker ID: when their permit (PLKS) expires */
    public array $permitExpiry = [];

    public string $clabQuotaId = '';

    /** Of the workers filled in here, how many someone else had recorded by the time this is saved, over every try. */
    #[Locked]
    public int $recordedMeanwhile = 0;

    public function mount(VdrBatch $batch, string $stage): void
    {
        abort_unless(isset(self::STAGES[$stage]), 404);

        $this->rememberFullPage();
        $this->batch = $batch;
        $this->stage = $stage;

        if ($this->workers->isEmpty()) {
            $this->backToBatch();

            return;
        }

        // Filled in with what is known
        $this->actionDate = today()->toDateString();
        foreach ($this->workers as $worker) {
            $this->entries[$worker->id] = (string) match ($stage) {
                'fwcms' => $worker->fwcms_ref,
                'calling-visa' => $worker->cv_receipt_no,
                'plks' => $worker->labourWorker?->permit_no,
            };
        }
        $this->fillInPermitExpiry();
        if ($this->clabQuotas->count() === 1) {
            $this->clabQuotaId = (string) $this->clabQuotas->first()->id;
        }
    }

    /** When each permit expires, unless it is filled in: what Labour has, or a year from today. Workers submitted to JIM meanwhile are waiting too. */
    private function fillInPermitExpiry(): void
    {
        foreach ($this->stage === 'plks' ? $this->workers : [] as $worker) {
            if (! array_key_exists($worker->id, $this->permitExpiry)) {
                $this->permitExpiry[$worker->id] = ($worker->labourWorker?->permit_expires_at ?? today()->addYear()->subDay())->toDateString();
            }
        }
    }

    /** @return array{title: string, button: string, icon: string, heading: string, date: string, entry: string, placeholder: string} */
    #[Computed]
    public function meta(): array
    {
        return self::STAGES[$this->stage];
    }

    /** The workers waiting for the stage: all of the batch's for FWCMS, then those whose CV is not printed or whose PLKS is not received yet. */
    #[Computed]
    public function workers(): Collection
    {
        $batch = $this->batch->loadMissing('workers.labourWorker');

        return match ($this->stage) {
            'fwcms' => $batch->status === 'approved' ? $batch->workers : new Collection,
            'calling-visa' => $batch->cvWaiting(),
            'plks' => $batch->plksWaiting(),
        };
    }

    /** The entry's name within a sentence: "permit no.", "CV receipt". */
    public function entryName(): string
    {
        $entry = $this->meta['entry'];

        return preg_match('/^[A-Z][a-z]/', $entry) ? lcfirst($entry) : $entry;
    }

    /** Whether workers may have the same entry: an FWCMS reference or a CV receipt covers several of them, a permit one. */
    public function canShare(): bool
    {
        return $this->stage !== 'plks';
    }

    /** What is filled in for $workerId, for the workers below as well, even if someone else has recorded that one meanwhile. */
    public function copyDown(int $workerId)
    {
        abort_unless($this->canShare(), 400);
        $ids = $this->batch->workers->modelKeys();
        $from = array_search($workerId, $ids, true);
        abort_if($from === false, 400);
        if ($this->workers->isEmpty()) {
            return $this->backAsNoneWaits();
        }

        foreach (array_intersect(array_slice($ids, $from + 1), $this->workers->modelKeys()) as $id) {
            $this->entries[$id] = $this->entries[$workerId] ?? '';
        }
        $this->resetValidation();
    }

    /** Whether some workers can be left for later: all but FWCMS, which takes the whole batch at once. */
    public function byWorker(): bool
    {
        return $this->stage !== 'fwcms';
    }

    /** Workers recorded at this stage before. */
    #[Computed]
    public function recorded(): int
    {
        return $this->byWorker() ? $this->batch->workers->whereNotNull($this->stage === 'plks' ? 'plks_printed_at' : 'cv_printed_at')->count() : 0;
    }

    /** CLAB quotas the batch can be submitted to FWCMS under. */
    #[Computed]
    public function clabQuotas(): Collection
    {
        return $this->stage === 'fwcms'
            ? VdrQuota::availableFor($this->batch)->withUsed()->orderBy('expires_at')->get()
            : new Collection;
    }

    public function submit()
    {
        if ($this->workers->isEmpty()) {
            return $this->backAsNoneWaits();
        }

        // Someone else may have recorded some of those filled in here meanwhile: what they recorded stands
        $waiting = array_flip($this->workers->modelKeys());
        $this->entries = array_map(fn (mixed $entry) => $this->cleaned($entry), $this->entries);
        $this->recordedMeanwhile += count(array_diff_key($this->filled(), $waiting));
        $this->entries = array_intersect_key($this->entries, $waiting);
        $this->fillInPermitExpiry();

        return match ($this->stage) {
            'fwcms' => $this->submitToFwcms(),
            'calling-visa' => $this->recordVisa(),
            'plks' => $this->recordPermits(),
        };
    }

    private function backAsNoneWaits()
    {
        return $this->backToBatch('Nothing saved: someone else has just changed the batch, and no worker waits for this step any more.', 'warning');
    }

    private function submitToFwcms()
    {
        $this->validate([
            'clabQuotaId' => ['required', Rule::in($this->clabQuotas->modelKeys())],
            ...$this->entryRules(),
            'actionDate' => $this->dateRules($this->batch->approvalRequest?->decided_at ?? $this->batch->submitted_at),
        ], [
            'clabQuotaId.required' => 'Choose the CLAB quota it is submitted under.',
        ], ['clabQuotaId' => 'CLAB quota', 'actionDate' => 'submission date', 'entries.*' => 'FWCMS reference']);

        $quota = VdrQuota::findOrFail((int) $this->clabQuotaId);
        $this->batch->submitToFwcms(auth()->user(), $quota, $this->entries, Carbon::parse($this->actionDate));

        return $this->backToBatch("Batch {$this->batch->batch_no} submitted to FWCMS under {$quota->approval_no}.");
    }

    private function recordVisa()
    {
        $this->validate([
            ...$this->entryRules(),
            'actionDate' => $this->dateRules($this->batch->fwcms_submitted_at),
        ], [], ['actionDate' => 'printed date', 'entries.*' => 'CV receipt']);

        $receipts = $this->filled();
        $this->batch->recordVisa(auth()->user(), $receipts, Carbon::parse($this->actionDate));
        $left = $this->batch->visaWaiting()->count();

        return $this->backToBatch('Calling Visa recorded for '.$this->counted(count($receipts)).".{$this->leftOut()} ".match ($left) {
            0 => 'Next: record who arrives.',
            1 => '1 still waits for a visa: record it once printed.',
            default => "{$left} still wait for a visa: record them once printed.",
        });
    }

    private function recordPermits()
    {
        $permits = $this->filled();
        // It comes once they were submitted, and paid for
        $recorded = $this->workers->whereIn('id', array_keys($permits));
        $submittedAt = $recorded->max('jim_submitted_at');
        $earliest = max($submittedAt, $recorded->max('plks_paid_at'));
        $latestPermit = Worker::latestPermitExpiry(null, strtotime($this->actionDate) ? Carbon::parse($this->actionDate) : null);
        $this->validate([
            ...$this->entryRules(),
            'permitExpiry' => ['required', 'array', ...($permits ? ['required_array_keys:'.implode(',', array_keys($permits))] : [])],
            // Only of those with a permit: the others are left for later
            ...array_fill_keys(array_map(fn (int $id) => "permitExpiry.{$id}", array_keys($permits)), ['required', 'date', 'after:actionDate', 'before_or_equal:'.$latestPermit->toDateString()]),
            'actionDate' => $this->dateRules($earliest),
        ], [
            'entries.*.regex' => Worker::PERMIT_NO_MESSAGE,
            'entries.*.unique' => 'Another worker has this permit no.',
            'actionDate.after_or_equal' => "It can't be before ".($earliest == $submittedAt ? 'they were submitted to JIM' : 'the PLKS was paid')." ({$earliest?->format('d M Y')}).",
            'permitExpiry.*.before_or_equal' => 'A work permit lasts a year: at most '.$latestPermit->format('d M Y').'.',
        ], ['actionDate' => 'date received', 'entries.*' => 'permit no.', 'permitExpiry.*' => 'permit expiry']);

        $this->batch->recordPermits(auth()->user(), collect($permits)->map(fn (string $permitNo, int $id) => [
            'permit_no' => $permitNo, 'expires_at' => $this->permitExpiry[$id],
        ])->all(), Carbon::parse($this->actionDate));
        $left = $this->batch->plksWaiting()->count();

        return $this->backToBatch(match (true) {
            $left > 0 => 'PLKS recorded for '.$this->counted(count($permits)).".{$this->leftOut()} {$left} not received yet: record ".($left === 1 ? 'it' : 'them').' once received.',
            default => 'PLKS recorded for '.$this->counted(count($permits)).".{$this->leftOut()} Next: their green cards.",
        });
    }

    /** An entry as it is saved: trimmed, and a permit no. in capitals. */
    private function cleaned(mixed $entry): string
    {
        $entry = is_string($entry) ? trim($entry) : '';

        return $this->stage === 'plks' ? strtoupper($entry) : $entry;
    }

    /** @return array<int, string> the entries filled in, by batch worker ID */
    private function filled(): array
    {
        return array_filter($this->entries, fn (string $entry) => $entry !== '');
    }

    /** " 1 worker filled in here was left out: someone else has just recorded them.", if any was. */
    private function leftOut(): string
    {
        return $this->recordedMeanwhile === 0 ? '' : " {$this->counted($this->recordedMeanwhile)} filled in here ".($this->recordedMeanwhile === 1 ? 'was' : 'were')
            .' left out: someone else has just recorded them.';
    }

    private function counted(int $workers): string
    {
        return $workers.' '.str('worker')->plural($workers);
    }

    /**
     * An entry for each of the workers. Recorded worker by worker, blank ones are left for later, and at least one is
     * filled in. A permit no. is its worker's alone, in all of Labour.
     *
     * @return array<string, mixed>
     */
    private function entryRules(): array
    {
        if (! $this->byWorker()) {
            return [
                'entries' => ['required', 'array', 'required_array_keys:'.implode(',', $this->workers->modelKeys())],
                'entries.*' => ['required', 'string', 'max:50'],
            ];
        }

        return [
            'entries' => ['array', function (string $attribute, mixed $value, Closure $fail): void {
                if (! $this->filled()) {
                    $fail($this->recordedMeanwhile ? "Nothing saved.{$this->leftOut()}" : "Fill in the {$this->entryName()} of at least one worker.");
                }
            }],
            'entries.*' => $this->canShare() ? ['nullable', 'string', 'max:50'] : Rule::forEach(fn (mixed $value, string $attribute): array => [
                'nullable', 'string', 'regex:'.Worker::PERMIT_NO_PATTERN, 'distinct:ignore_case',
                Rule::unique('workers', 'permit_no')->ignore($this->workers->find((int) Str::afterLast($attribute, '.'))?->worker_id),
            ]),
        ];
    }

    /** @return list<string> a date from $after up to today */
    private function dateRules(?\DateTimeInterface $after): array
    {
        return ['required', 'date', 'before_or_equal:today', ...($after ? ['after_or_equal:'.$after->format('Y-m-d')] : [])];
    }

    public function render()
    {
        return view('livewire.vdr.batches.record-stage')
            ->layout($this->batchLayout())
            ->title($this->meta['title'].' · Batch '.$this->batch->batch_no);
    }
}
