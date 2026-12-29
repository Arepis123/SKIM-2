<?php

namespace App\Livewire\Vdr\Batches;

use App\Livewire\Concerns\PicksVdrBiodata;
use App\Models\VdrBatch;
use App\Models\VdrBiodata;
use App\Models\VdrLog;
use App\Models\VdrWorkorder;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Register batch: a new application for workers from one country under a workorder, with who sent it. Whoever
 * registers it at the counter is its attending officer; its person in charge is whoever processes it (VdrBatch::markProcessed).
 * The workers come from the candidates (VDR > Candidates), no more than the quota has places for. The batch starts as
 * a draft, so workers can still be added or taken out.
 */
#[Layout('layouts.app')]
#[Title('Register Batch')]
class Create extends Component
{
    use PicksVdrBiodata;

    public VdrWorkorder $workorder;

    public string $country = '';

    public string $branch = 'KL';

    public string $submittedAt = '';

    public string $receiptNo = '';

    public string $senderName = '';

    public string $senderIcNo = '';

    /** International, as flux:phone gives it (PhoneNumber) */
    public string $senderPhone = '';

    public string $senderEmail = '';

    public bool $isReplacement = false;

    public string $replacementAt = '';

    public string $replacementReason = '';

    public function mount(VdrWorkorder $workorder): void
    {
        $this->workorder = $workorder;
        $contractor = $workorder->contractor;

        // The same country and branch as the last batch, the contractor's person in charge as the sender
        $last = $workorder->latestBatch;
        $this->country = $last?->country ?? '';
        $this->branch = $last?->branch ?? 'KL';
        $this->submittedAt = today()->toDateString();
        $this->senderName = $contractor->pic_name;
        $this->senderPhone = PhoneNumber::international($contractor->phone);
        $this->senderEmail = $contractor->email ?? '';

        // From a batch with workers who did not turn up: a replacement for them, from the same country
        $replacing = $workorder->batches()->where('id', (int) request()->query('replacing'))->first();
        if ($ptm = $replacing?->workers()->where('is_ptm', true)->count()) {
            $this->country = $replacing->country;
            $this->isReplacement = true;
            $this->replacementAt = $this->submittedAt;
            $this->replacementReason = "Replacing {$ptm} ".str('worker')->plural($ptm)." who did not turn up in batch {$replacing->batch_no}.";
        }
    }

    protected function pickingFor(): VdrWorkorder
    {
        return $this->workorder;
    }

    protected function pickingCountry(): string
    {
        return in_array($this->country, VdrBiodata::COUNTRIES, true) ? $this->country : '';
    }

    /** Workers from another country can't be in the batch. */
    public function updatedCountry(): void
    {
        $this->reset('biodataIds', 'biodataSearch', 'candidatesShown');
    }

    public function updatedIsReplacement(bool $on): void
    {
        if ($on && $this->replacementAt === '') {
            $this->replacementAt = $this->submittedAt;
        }
    }

    public function submit()
    {
        if ($this->dropUnavailable()) {
            return null;
        }

        // Typed the Malaysian way, it is checked as flux:phone would give it
        $this->senderPhone = PhoneNumber::international($this->senderPhone);

        $this->validate(array_merge([
            'country' => ['required', Rule::in(VdrBiodata::COUNTRIES)],
            'branch' => ['required', Rule::in(array_keys(VdrBatch::BRANCHES))],
            'submittedAt' => ['required', 'date', 'before_or_equal:today', 'after_or_equal:'.$this->workorder->submitted_at->toDateString()],
            'receiptNo' => ['nullable', 'string', 'max:50'],
            'senderName' => ['required', 'string', 'max:255'],
            'senderIcNo' => ['nullable', 'string', 'max:20'],
            'senderPhone' => ['required', 'string', 'regex:'.PhoneNumber::INTERNATIONAL],
            'senderEmail' => ['nullable', 'email', 'max:255'],
            'replacementAt' => [Rule::requiredIf($this->isReplacement), 'nullable', 'date', 'before_or_equal:today'],
            'replacementReason' => [Rule::requiredIf($this->isReplacement), 'nullable', 'string', 'max:255'],
        ], $this->biodataRules()), array_merge($this->biodataMessages(), [
            'submittedAt.after_or_equal' => 'The batch cannot be submitted before the workorder ('.$this->workorder->submitted_at->format('d M Y').').',
            'senderPhone.regex' => PhoneNumber::MESSAGE,
        ]), [
            'submittedAt' => 'submit date',
            'receiptNo' => 'receipt no.',
            'senderIcNo' => 'sender IC no.',
            'senderPhone' => 'sender phone',
            'senderEmail' => 'sender email',
            'replacementAt' => 'replacement date',
            'replacementReason' => 'replacement reason',
        ]);

        $batch = DB::transaction(function () {
            $batch = $this->workorder->batches()->create([
                'batch_no' => VdrBatch::nextBatchNo(),
                'status' => 'draft',
                'country' => $this->country,
                'branch' => $this->branch,
                'submitted_at' => $this->submittedAt,
                'receipt_no' => trim($this->receiptNo) ?: null,
                'attending_officer' => auth()->user()->name,
                'sender_name' => trim($this->senderName),
                'sender_ic_no' => trim($this->senderIcNo) ?: null,
                'sender_phone' => trim($this->senderPhone),
                'sender_email' => trim($this->senderEmail) ?: null,
                'is_replacement' => $this->isReplacement,
                'replacement_at' => $this->isReplacement ? $this->replacementAt : null,
                'replacement_reason' => $this->isReplacement ? trim($this->replacementReason) : null,
            ]);
            $picked = $this->pickedBiodata();
            $batch->addWorkers($picked);
            VdrLog::event($batch, 'Batch registered as a draft with '.$picked->count().' '.str('worker')->plural($picked->count()).'.', auth()->user()->name);
            VdrLog::event($this->workorder, "Batch {$batch->batch_no} registered: ".$picked->count().' '.str('worker')->plural($picked->count())." from {$batch->country}.", auth()->user()->name);

            return $batch;
        });

        $count = count($this->biodataIds);
        $left = $this->workorder->quotaLeft();
        session()->flash('toast', "Batch {$batch->batch_no} registered as a draft with {$count} ".str('worker')->plural($count).". {$left} ".str('place')->plural($left).' left in the quota.');

        return $this->redirect(route('vdr.batches.show', $batch), navigate: true);
    }

    public function render()
    {
        $this->workorder->loadMissing('contractor', 'quota');

        return view('livewire.vdr.batches.create', [
            'ptmCount' => $this->workorder->workers()->where('is_ptm', true)->count(),
        ]);
    }
}
