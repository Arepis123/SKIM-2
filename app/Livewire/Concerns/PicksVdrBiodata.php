<?php

namespace App\Livewire\Concerns;

use App\Models\VdrBiodata;
use App\Models\VdrWorkorder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;

/**
 * Choosing workers for a VDR batch from the recruitment system's biodata: from the batch's country, the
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

    /** @return array<string, array<int, mixed>> */
    protected function biodataRules(): array
    {
        // Only the selected ones are checked: a country can have thousands of candidates waiting.
        $available = VdrBiodata::availableFor($this->pickingFor(), $this->pickingCountry())
            ->whereKey(array_map('intval', $this->biodataIds))->pluck('id')->all();

        return [
            'biodataIds' => ['required', 'array', 'min:1', function (string $attribute, mixed $value, \Closure $fail) {
                if ($problem = $this->pickingFor()->takeProblem(count($value))) {
                    $fail($problem);
                }
            }],
            'biodataIds.*' => [Rule::in($available)],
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
