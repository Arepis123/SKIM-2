<?php

namespace App\Livewire\Vdr\Quotas;

use App\Livewire\Concerns\SearchesContractors;
use App\Models\Contractor;
use App\Models\VdrLog;
use App\Models\VdrQuota;
use App\Support\VdrBiodata;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * VDR > Quota > New CLAB quota (/vdr/quotas/create), or correcting any quota (/vdr/quotas/{quota}/edit). A CLAB quota
 * is CLAB's approval from KDN, general (for workers from one country, or any) or case-to-case (for one contractor). A
 * client quota and its Act 446 approval come with a new workorder; here only their figures and dates are corrected.
 * A quota can't approve fewer workers than already use it.
 */
#[Layout('layouts.app')]
class Form extends Component
{
    use SearchesContractors;

    /** The quota being edited, or null for a new CLAB quota. */
    #[Locked]
    public ?int $editingId = null;

    public string $approvalNo = '';

    public string $remarks = '';

    /** A CLAB quota's type (VdrQuota::CLAB_TYPES). */
    public string $type = 'clab';

    /** A case-to-case CLAB quota's contractor. */
    public string $contractorId = '';

    /** What is typed in the contractor picker. */
    public string $contractorSearch = '';

    /** A general CLAB quota's source country, or '' for any. */
    public string $country = '';

    public string $approvedCount = '';

    public string $approvedAt = '';

    public string $expiresAt = '';

    public function mount(?VdrQuota $quota = null): void
    {
        if (! $quota?->exists) {
            return;
        }

        $this->fill([
            'editingId' => $quota->id,
            'approvalNo' => $quota->approval_no,
            'remarks' => (string) $quota->remarks,
            'type' => $quota->type ?? 'clab',
            'contractorId' => (string) $quota->contractor_id,
            'country' => (string) $quota->country,
            'approvedCount' => (string) $quota->approved_count,
            'approvedAt' => (string) $quota->approved_at?->toDateString(),
            'expiresAt' => $quota->expires_at->toDateString(),
        ]);
    }

    /** A quota approval is valid for a year: suggest the expiry date. */
    public function updatedApprovedAt(): void
    {
        if ($this->approvedAt !== '' && $this->editingId === null) {
            $this->expiresAt = Carbon::parse($this->approvedAt)->addYear()->subDay()->toDateString();
        }
    }

    #[Computed]
    public function editing(): ?VdrQuota
    {
        return $this->editingId ? VdrQuota::withUsed()->with('workorder.contractor')->find($this->editingId) : null;
    }

    #[Computed]
    public function contractorOptions()
    {
        return $this->contractorOptionsFor(Contractor::where('status', 'active'), $this->contractorSearch, $this->contractorId);
    }

    /** Save a new CLAB quota, or changes to any quota, and go back to its tab of the Quota page. */
    public function submit()
    {
        $quota = $this->editing;
        $clab = ! $quota || $quota->isClab();
        $used = $quota?->used() ?? 0;

        $this->validate([
            'approvalNo' => ['required', 'string', 'max:100', ...($clab ? [Rule::unique('vdr_quotas', 'approval_no')->where('kind', 'clab')->ignore($quota?->id)] : [])],
            'remarks' => ['nullable', 'string', 'max:255'],
            'type' => [Rule::requiredIf($clab), Rule::in(array_keys(VdrQuota::CLAB_TYPES))],
            'contractorId' => [Rule::requiredIf($clab && $this->type === 'case_to_case'), 'nullable', Rule::exists('contractors', 'id')],
            'country' => ['nullable', Rule::in(VdrBiodata::COUNTRIES)],
            'approvedCount' => ['required', 'integer', 'min:'.max(1, $used), 'max:10000'],
            'approvedAt' => ['required', 'date', 'before_or_equal:today'],
            'expiresAt' => ['required', 'date', 'after:approvedAt'],
        ], [
            'approvedCount.min' => $used ? "{$used} ".str('worker')->plural($used).' already use this quota, so it cannot approve fewer.' : 'The quota must approve at least one worker.',
            'contractorId.required' => 'A case-to-case quota is for one contractor: choose it.',
        ], [
            'approvalNo' => 'approval no.', 'contractorId' => 'contractor', 'approvedCount' => 'workers approved',
            'approvedAt' => 'approval date', 'expiresAt' => 'expiry date',
        ]);

        $values = [
            'approval_no' => trim($this->approvalNo),
            'remarks' => trim($this->remarks) ?: null,
            'approved_count' => (int) $this->approvedCount,
            'approved_at' => $this->approvedAt,
            'expires_at' => $this->expiresAt,
        ];
        if ($clab) {
            $caseToCase = $this->type === 'case_to_case';
            $values += [
                'type' => $this->type,
                'contractor_id' => $caseToCase ? (int) $this->contractorId : null,
                'country' => ! $caseToCase && $this->country !== '' ? $this->country : null,
            ];
        }

        DB::transaction(function () use ($quota, $values) {
            if (! $quota) {
                VdrQuota::create(['kind' => 'clab'] + $values);

                return;
            }

            $quota->update($values);
            if ($quota->workorder) {
                $what = $quota->kind === 'act446' ? 'Act 446 approval' : 'Quota approval';
                VdrLog::event($quota->workorder, "{$what} changed: {$quota->approval_no}, {$quota->approved_count} ".str('worker')->plural($quota->approved_count).', valid until '.$quota->expires_at->format('d M Y').'.', auth()->user()->name);
            }
        });

        session()->flash('toast', $quota ? "Quota {$values['approval_no']} saved." : "CLAB quota {$values['approval_no']} added.");
        $kind = $quota?->kind ?? 'clab';

        return $this->redirect(route('vdr.quotas.index', $kind === 'clab' ? [] : ['kind' => $kind]), navigate: true);
    }

    public function render()
    {
        $editing = $this->editing;

        return view('livewire.vdr.quotas.form')
            ->title($editing ? 'Edit Quota '.$editing->approval_no : 'New CLAB Quota');
    }
}
