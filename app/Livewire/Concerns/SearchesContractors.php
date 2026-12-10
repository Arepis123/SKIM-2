<?php

namespace App\Livewire\Concerns;

use App\Models\Contractor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * A contractor picker that searches as you type (a Flux combobox): there are thousands of contractors, too many to
 * list in full. It offers CLAB first, then by name, up to CONTRACTOR_OPTIONS of those matching the name or CLAB ID,
 * and always the one chosen, so its name shows.
 */
trait SearchesContractors
{
    public const CONTRACTOR_OPTIONS = 20;

    /**
     * @param  Builder<Contractor>  $contractors  the contractors that may be chosen
     * @return Collection<int, Contractor>
     */
    protected function contractorOptionsFor(Builder $contractors, string $search, string $chosenId): Collection
    {
        $columns = ['contractors.id', 'contractors.name', 'contractors.clab_id'];
        $term = trim($search);

        $options = (clone $contractors)
            ->when($term !== '', fn (Builder $query) => $query->where(fn (Builder $q) => $q
                ->where('contractors.name', 'like', "%{$term}%")
                ->orWhere('contractors.clab_id', 'like', "%{$term}%")))
            ->orderByRaw('contractors.clab_id = ? desc', [Contractor::CLAB_ID])
            ->orderBy('contractors.name')
            ->limit(self::CONTRACTOR_OPTIONS)
            ->get($columns);

        if ($chosenId !== '' && ! $options->contains('id', (int) $chosenId) && ($chosen = (clone $contractors)->find((int) $chosenId, $columns))) {
            $options->prepend($chosen);
        }

        return $options;
    }
}
