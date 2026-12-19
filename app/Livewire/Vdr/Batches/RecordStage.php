<?php

namespace App\Livewire\Vdr\Batches;

use App\Livewire\Concerns\OpensFromBatch;
use App\Models\VdrBatch;
use App\Models\VdrQuota;
use App\Models\Worker;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * VDR > Batch > a stage with an entry for every worker (/vdr/batches/{batch}/record/{stage}): submitting to FWCMS
 * under a CLAB quota with each worker's FWCMS reference, the Calling Visa with each worker's CV receipt, or each
 * handed-over worker's work permit (PLKS). The batch's other stages are recorded on its page (VdrBatch::NEXT_ACTIONS).
 * Opened once the stage is no longer the batch's next, it goes back to the batch page.
 */
class RecordStage extends Component
{
    use OpensFromBatch;

    /** Stage => the batch status it is recorded at, and its wording. */
    public const STAGES = [
        'fwcms' => [
            'status' => 'approved', 'title' => 'Submit to FWCMS', 'button' => 'Submit to FWCMS', 'icon' => 'send',
            'heading' => 'Submission', 'date' => 'Submission date', 'entry' => 'FWCMS reference', 'placeholder' => 'e.g. BPA/FWCMS/RDAW1152531507',
        ],
        'calling-visa' => [
            'status' => 'submitted', 'title' => 'Record Calling Visa', 'button' => 'Record Calling Visa', 'icon' => 'stamp',
            'heading' => 'Calling Visa', 'date' => 'Approval date', 'entry' => 'CV receipt', 'placeholder' => 'e.g. 260272926G',
        ],
        'plks' => [
            'status' => 'handed_over', 'title' => 'Record PLKS', 'button' => 'Record PLKS', 'icon' => 'id-card',
            'heading' => 'Work permits (PLKS)', 'date' => 'Issue date', 'entry' => 'Permit no.', 'placeholder' => 'e.g. EP900516228180525F09',
        ],
    ];

    public VdrBatch $batch;

    #[Locked]
    public string $stage = '';

    /** When the stage happened: submitted, Calling Visa approved, or PLKS issued. */
    public string $actionDate = '';

    /** @var array<int, string> per batch worker ID: their FWCMS reference, CV receipt or permit no. */
    public array $entries = [];

    /** @var array<int, string> per batch worker ID: when their permit (PLKS) expires */
    public array $permitExpiry = [];

    public string $clabQuotaId = '';

    public function mount(VdrBatch $batch, string $stage): void
    {
        abort_unless(isset(self::STAGES[$stage]), 404);

        $this->rememberFullPage();
        $this->batch = $batch;
        $this->stage = $stage;

        if ($batch->status !== $this->meta['status']) {
            $this->backToBatch();

            return;
        }

        // Filled in with what is known: FWCMS references and CV receipts for every worker, permits for those handed over
        $this->actionDate = today()->toDateString();
        foreach ($this->workers as $worker) {
            $this->entries[$worker->id] = (string) match ($stage) {
                'fwcms' => $worker->fwcms_ref,
                'calling-visa' => $worker->cv_receipt_no,
                'plks' => $worker->labourWorker?->permit_no,
            };
            if ($stage === 'plks') {
                $this->permitExpiry[$worker->id] = today()->addYear()->subDay()->toDateString();
            }
        }
        if ($this->clabQuotas->count() === 1) {
            $this->clabQuotaId = (string) $this->clabQuotas->first()->id;
        }
    }

    /** @return array{status: string, title: string, button: string, icon: string, heading: string, date: string, entry: string, placeholder: string} */
    #[Computed]
    public function meta(): array
    {
        return self::STAGES[$this->stage];
    }

    /** The workers with an entry: all of the batch's, or for PLKS those handed over. */
    #[Computed]
    public function workers(): Collection
    {
        $workers = $this->batch->workers()->with('labourWorker')->orderBy('id')->get();

        return $this->stage === 'plks' ? $workers->whereNotNull('worker_id')->values() : $workers;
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
        abort_unless($this->batch->status === $this->meta['status'], 400);

        return match ($this->stage) {
            'fwcms' => $this->submitToFwcms(),
            'calling-visa' => $this->recordVisa(),
            'plks' => $this->recordPermits(),
        };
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
        ], [], ['actionDate' => 'approval date', 'entries.*' => 'CV receipt']);

        $this->batch->recordVisa(auth()->user(), $this->entries, Carbon::parse($this->actionDate));

        return $this->backToBatch("Calling Visa recorded for batch {$this->batch->batch_no}. Next: record who arrives.");
    }

    private function recordPermits()
    {
        $ids = $this->workers->modelKeys();
        $latestPermit = Worker::latestPermitExpiry(null, strtotime($this->actionDate) ? Carbon::parse($this->actionDate) : null);
        $this->validate([
            ...$this->entryRules(),
            'permitExpiry' => ['required', 'array', 'required_array_keys:'.implode(',', $ids)],
            'permitExpiry.*' => ['required', 'date', 'after:actionDate', 'before_or_equal:'.$latestPermit->toDateString()],
            'actionDate' => $this->dateRules($this->batch->handed_over_at),
        ], [
            'permitExpiry.*.before_or_equal' => 'A work permit lasts a year: at most '.$latestPermit->format('d M Y').'.',
        ], ['actionDate' => 'issue date', 'entries.*' => 'permit no.', 'permitExpiry.*' => 'permit expiry']);

        $this->batch->recordPermits(auth()->user(), collect($ids)->mapWithKeys(fn (int $id) => [
            $id => ['permit_no' => $this->entries[$id], 'expires_at' => $this->permitExpiry[$id]],
        ])->all(), Carbon::parse($this->actionDate));

        return $this->backToBatch("PLKS recorded. Batch {$this->batch->batch_no} is complete.");
    }

    /**
     * One entry for each of the workers, all different.
     *
     * @return array<string, list<string>>
     */
    private function entryRules(): array
    {
        return [
            'entries' => ['required', 'array', 'required_array_keys:'.implode(',', $this->workers->modelKeys())],
            'entries.*' => ['required', 'string', 'max:50', 'distinct:ignore_case'],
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
