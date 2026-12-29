<?php

namespace App\Livewire\Vdr\Workorders;

use App\Livewire\Concerns\KeepsVdrDocuments;
use App\Livewire\Concerns\KeepsVdrLog;
use App\Livewire\Concerns\TagsTheRecord;
use App\Livewire\Concerns\ViewOnlyInModule;
use App\Models\VdrLog;
use App\Models\VdrWorkorder;
use Flux\Flux;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Workorder details: how much of the quota is used, the batches in the order they were registered (with the
 * places left after each), the contractor, the quota approval, the basic required documents (each ticked off
 * with the date it was received), the workorder's own documents and its tracking log. Staff register new
 * batches from here.
 */
#[Layout('layouts.app')]
#[Title('Workorder Details')]
class Show extends Component implements ViewOnlyInModule
{
    use KeepsVdrDocuments;
    use KeepsVdrLog;
    use TagsTheRecord;

    public VdrWorkorder $workorder;

    /** @var array<string, string> REQUIRED_DOCUMENTS key => date received ('' = not yet) */
    public array $received = [];

    public function viewOnlyModule(): string
    {
        return 'vdr';
    }

    public function viewOnlyActions(): array
    {
        return ['downloadDocument'];
    }

    public function viewOnlyProperties(): array
    {
        return ['tags'];
    }

    public function mount(VdrWorkorder $workorder): void
    {
        $this->workorder = $workorder;
        foreach (VdrWorkorder::REQUIRED_DOCUMENTS as $key => $document) {
            $this->received[$key] = $workorder->documentReceived($key)['on'] ?? '';
        }

        if (session()->has('toast')) {
            Flux::toast(variant: 'success', text: session('toast'));
        }
    }

    protected function logOwner(): VdrWorkorder
    {
        return $this->workorder;
    }

    protected function documentOwner(): VdrWorkorder
    {
        return $this->workorder;
    }

    protected function taggedRecord(): VdrWorkorder
    {
        return $this->workorder;
    }

    /** A required document's date received was picked (ticked off, by whoever picked it) or cleared. */
    public function updatedReceived(?string $value, string $key): void
    {
        abort_unless(isset(VdrWorkorder::REQUIRED_DOCUMENTS[$key]), 400);
        $this->validate(["received.{$key}" => ['nullable', 'date', 'before_or_equal:today']], [
            "received.{$key}.before_or_equal" => 'The date received cannot be in the future.',
        ]);

        $received = $this->workorder->documents_received ?? [];
        $label = VdrWorkorder::REQUIRED_DOCUMENTS[$key]['label'];
        if ($value) {
            $on = Carbon::parse($value);
            $received[$key] = ['on' => $on->toDateString(), 'by' => auth()->user()->name];
            $event = "Required document received on {$on->format('d M Y')}: {$label}.";
        } else {
            unset($received[$key]);
            $event = "Required document no longer marked received: {$label}.";
        }

        $this->workorder->update(['documents_received' => $received ?: null]);
        VdrLog::event($this->workorder, $event, auth()->user()->name);
    }

    public function render()
    {
        $this->workorder->load([
            'contractor', 'quota', 'act446Quota', 'logs', 'documents',
            'batches' => fn ($q) => $q->with('approvalRequest.steps')->withCount(['workers', 'workers as own_count' => fn ($q) => $q->where('biodata_type', 'own'), 'workers as ptm_count' => fn ($q) => $q->where('is_ptm', true),
                'workers as to_arrive_count' => fn ($q) => $q->where('is_ptm', false)->whereNull('entry_date')]),
        ])->loadCount('workers');

        return view('livewire.vdr.workorders.show');
    }
}
