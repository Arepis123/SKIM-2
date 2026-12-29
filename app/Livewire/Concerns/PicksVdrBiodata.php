<?php

namespace App\Livewire\Concerns;

use App\Models\VdrBiodata;
use App\Models\VdrWorkorder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;

/**
 * Choosing workers for a VDR batch from the candidates (VDR > Candidates): from the batch's country, the
 * contractor's own (OWN) candidates and CLAB's, not applied for yet. No more than the quota has places for.
 * The list shows CANDIDATES_PAGE at a time ("Show more"), as a country can have thousands waiting.
 * Used by Register batch and by Add workers on a draft batch.
 */
trait PicksVdrBiodata
{
    public const CANDIDATES_PAGE = 50;

    /** @var array<int, string> Selected biodata IDs. */
    public array $biodataIds = [];

    public string $biodataSearch = '';

    /** How many candidates the list shows. */
    public int $candidatesShown = self::CANDIDATES_PAGE;

    /** The workorder whose quota the workers use. */
    abstract protected function pickingFor(): VdrWorkorder;

    /** The batch's country: only candidates from there can be picked. */
    abstract protected function pickingCountry(): string;

    /** Candidates that can be picked, the contractor's own first, as many as the list shows. */
    #[Computed]
    public function candidates(): Collection
    {
        if ($this->pickingCountry() === '') {
            return new Collection;
        }

        return $this->candidatesQuery()->with('recruiter')
            ->orderByDesc('type') // own before clab
            ->orderBy('name')
            ->orderBy('id')
            ->limit($this->candidatesShown)
            ->get();
    }

    /** How many candidates match, shown or not. */
    #[Computed]
    public function candidateCount(): int
    {
        return $this->pickingCountry() === '' ? 0 : $this->candidatesQuery()->count();
    }

    public function showMoreCandidates(): void
    {
        $this->candidatesShown += self::CANDIDATES_PAGE;
    }

    /** A new search starts the list again from the top. */
    public function updatedBiodataSearch(): void
    {
        $this->reset('candidatesShown');
    }

    /** Candidates that can be picked, matching the search. */
    private function candidatesQuery(): Builder
    {
        $term = trim($this->biodataSearch);

        return VdrBiodata::availableFor($this->pickingFor(), $this->pickingCountry())
            ->when($term !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('name', 'like', "%{$term}%")
                ->orWhere('passport_no', 'like', "%{$term}%")
                ->orWhere('reference_no', 'like', "%{$term}%")
                ->orWhereRelation('recruiter', 'name', 'like', "%{$term}%")));
    }

    /** Back from the Candidates page in the other tab: the list is read again. */
    public function refreshCandidates(): void
    {
        $this->dropUnavailable();
    }

    public function updatedBiodataIds(): void
    {
        $this->resetValidation('biodataIds');
    }

    /**
     * Takes off the selection whoever can no longer be applied for, as they are off the list too: put in a batch,
     * changed or deleted by someone else meanwhile. Says who, above the list.
     *
     * @return bool whether anyone was
     */
    protected function dropUnavailable(): bool
    {
        $available = $this->availableSelected();
        $gone = array_diff(array_map(intval(...), $this->biodataIds), $available);
        if (! $gone) {
            return false;
        }

        $this->biodataIds = array_map(strval(...), $available);
        $names = VdrBiodata::whereKey($gone)->orderBy('name')->pluck('name');
        if ($deleted = count($gone) - $names->count()) {
            $names->push("{$deleted} deleted from Candidates");
        }
        $this->addError('biodataIds', 'Taken off the selection, as they can no longer be applied for here: '.$names->join(', ', ' and ').'. Check the list, then try again.');

        return true;
    }

    /** @return list<int> the selected candidates that can still be picked. Only those are looked up: a country can have thousands. */
    private function availableSelected(): array
    {
        return VdrBiodata::availableFor($this->pickingFor(), $this->pickingCountry())->whereKey(array_map(intval(...), $this->biodataIds))->orderBy('id')->pluck('id')->all();
    }

    /** @return array<string, array<int, mixed>> */
    protected function biodataRules(): array
    {
        return [
            'biodataIds' => ['required', 'array', 'min:1', function (string $attribute, mixed $value, \Closure $fail) {
                if ($problem = $this->pickingFor()->takeProblem(count($value))) {
                    $fail($problem);
                }
            }],
            'biodataIds.*' => [Rule::in($this->availableSelected())],
        ];
    }

    /** @return array<string, string> */
    protected function biodataMessages(): array
    {
        return [
            'biodataIds.required' => 'Select at least one worker.',
            'biodataIds.*.in' => 'One of the selected workers can no longer be applied for. Check the list and try again.',
        ];
    }

    /** The selected candidates, in the order they came in. */
    protected function pickedBiodata(): Collection
    {
        return VdrBiodata::whereKey(array_map('intval', $this->biodataIds))->orderBy('id')->get();
    }
}
