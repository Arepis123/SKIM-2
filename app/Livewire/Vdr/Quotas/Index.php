<?php

namespace App\Livewire\Vdr\Quotas;

use App\Livewire\Concerns\SearchesContractors;
use App\Models\Contractor;
use App\Models\VdrBiodata;
use App\Models\VdrLog;
use App\Models\VdrQuota;
use Flux\Flux;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * VDR > Quota: every quota approval and its balance, in three tabs as on the legacy Quota page (VdrQuota::KINDS):
 * CLAB's own quotas, each contractor's quota (client) and each workorder's Act 446 approval. Staff add CLAB's
 * quotas here and correct any quota; a client quota and its 446 approval come with a new workorder.
 */
#[Layout('layouts.app')]
#[Title('Quota')]
class Index extends Component
{
    use SearchesContractors;
    use WithPagination;

    private const SORTABLE = ['id' => 'vdr_quotas.id', 'approved_at' => 'vdr_quotas.approved_at', 'expires_at' => 'vdr_quotas.expires_at'];

    private const FILTERS = ['search', 'state'];

    /** A VdrQuota::KINDS key: the tab. */
    #[Url(except: 'clab')]
    public string $kind = 'clab';

    #[Url(except: '')]
    public string $search = '';

    /** A VdrQuota::STATES key. */
    #[Url(except: '')]
    public string $state = '';

    #[Url(except: 'id')]
    public string $sortBy = 'id';

    #[Url(except: 'desc')]
    public string $sortDirection = 'desc';

    /** The quota being edited, or null for a new CLAB quota. */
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

    public function mount(): void
    {
        if (! isset(VdrQuota::KINDS[$this->kind])) {
            $this->kind = 'clab';
        }
    }

    public function updated(string $property): void
    {
        if ($property === 'kind') {
            $this->kind = isset(VdrQuota::KINDS[$this->kind]) ? $this->kind : 'clab';
            $this->reset(...self::FILTERS);
            $this->resetPage();
        }

        if (in_array($property, self::FILTERS, true)) {
            $this->resetPage();
        }
    }

    /** A quota approval is valid for a year: suggest the expiry date. */
    public function updatedApprovedAt(): void
    {
        if ($this->approvedAt !== '' && $this->editingId === null) {
            $this->expiresAt = Carbon::parse($this->approvedAt)->addYear()->subDay()->toDateString();
        }
    }

    public function sort(string $column): void
    {
        if (! array_key_exists($column, self::SORTABLE)) {
            return;
        }

        if ($this->sortBy === $column) {
            $this->sortDirection = $this->sortDirection === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sortBy = $column;
            $this->sortDirection = 'asc';
        }

        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset(...self::FILTERS);
        $this->resetPage();
    }

    public function hasFilters(): bool
    {
        return trim($this->search) !== '' || isset(VdrQuota::STATES[$this->state]);
    }

    /** The tab's quotas: search, filter, sort, with the places each has used. */
    private function query(): Builder
    {
        $term = '%'.trim($this->search).'%';

        return VdrQuota::ofKind($this->kind)
            ->leftJoin('vdr_workorders', 'vdr_workorders.id', '=', 'vdr_quotas.vdr_workorder_id')
            ->leftJoin('contractors', 'contractors.id', '=', DB::raw('coalesce(vdr_workorders.contractor_id, vdr_quotas.contractor_id)'))
            ->when(trim($this->search) !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('vdr_quotas.approval_no', 'like', $term)
                ->orWhere('vdr_quotas.remarks', 'like', $term)
                ->orWhere('vdr_workorders.workorder_no', 'like', $term)
                ->orWhere('contractors.name', 'like', $term)
                ->orWhere('contractors.clab_id', 'like', $term)));
    }

    #[Computed]
    public function quotas()
    {
        $column = self::SORTABLE[$this->sortBy] ?? 'vdr_quotas.id';

        return $this->query()
            ->withUsed()
            ->with('workorder.contractor', 'contractor')
            ->when(isset(VdrQuota::STATES[$this->state]), fn ($q) => $q->inState($this->state))
            ->orderBy($column, $this->sortDirection === 'asc' ? 'asc' : 'desc')
            ->orderByDesc('vdr_quotas.id')
            ->paginate(15);
    }

    /** @return array<string, int> quotas of this tab in each state (for the filter), with the search applied */
    #[Computed]
    public function stateCounts(): array
    {
        return collect(VdrQuota::STATES)->map(fn ($label, string $state) => $this->query()->inState($state)->count())->all();
    }

    /** @return array<string, int> quotas of each kind (the tabs) */
    #[Computed]
    public function kindCounts(): array
    {
        return VdrQuota::query()->selectRaw('kind, count(*) as total')->groupBy('kind')->pluck('total', 'kind')->all();
    }

    /**
     * The figures above the tabs: places left in valid quotas of each kind, and quotas expiring with places unused.
     *
     * @return array<string, int>
     */
    #[Computed]
    public function stats(): array
    {
        $open = VdrQuota::openByKind();
        $left = fn (string $kind) => $open[$kind]['places'] ?? 0;
        $quotas = fn (string $kind) => $open[$kind]['quotas'] ?? 0;

        return [
            'clab' => $left('clab'), 'clabQuotas' => $quotas('clab'),
            'client' => $left('client'), 'clientQuotas' => $quotas('client'),
            'act446' => $left('act446'), 'act446Quotas' => $quotas('act446'),
            'expiring' => VdrQuota::inState('expiring')->count(),
        ];
    }

    #[Computed]
    public function contractorOptions()
    {
        return $this->contractorOptionsFor(Contractor::where('status', 'active'), $this->contractorSearch, $this->contractorId);
    }

    #[Computed]
    public function editing(): ?VdrQuota
    {
        return $this->editingId ? VdrQuota::withUsed()->with('workorder.contractor')->find($this->editingId) : null;
    }

    public function startNew(): void
    {
        $this->reset('editingId', 'approvalNo', 'remarks', 'type', 'contractorId', 'contractorSearch', 'country', 'approvedCount', 'approvedAt', 'expiresAt');
        $this->resetValidation();
        unset($this->editing);
        Flux::modal('quota-form')->show();
    }

    public function startEdit(int $id): void
    {
        $quota = VdrQuota::findOrFail($id);
        $this->editingId = $quota->id;
        $this->approvalNo = $quota->approval_no;
        $this->remarks = (string) $quota->remarks;
        $this->type = $quota->type ?? 'clab';
        $this->contractorId = (string) $quota->contractor_id;
        $this->country = (string) $quota->country;
        $this->approvedCount = (string) $quota->approved_count;
        $this->approvedAt = (string) $quota->approved_at?->toDateString();
        $this->expiresAt = $quota->expires_at->toDateString();
        $this->resetValidation();
        unset($this->editing);
        Flux::modal('quota-form')->show();
    }

    /** Save a new CLAB quota, or changes to any quota. A quota can't approve fewer workers than already use it. */
    public function save(): void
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

        Flux::modal('quota-form')->close();
        Flux::toast(variant: 'success', text: $quota ? "Quota {$values['approval_no']} saved." : "CLAB quota {$values['approval_no']} added.");
        if (! $quota) {
            $this->kind = 'clab';
        }
        $this->reset('editingId');
        unset($this->quotas, $this->stats, $this->kindCounts, $this->stateCounts);
    }

    public function render()
    {
        return view('livewire.vdr.quotas.index');
    }
}
