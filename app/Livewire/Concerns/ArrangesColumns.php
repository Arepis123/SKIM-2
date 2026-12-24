<?php

namespace App\Livewire\Concerns;

use App\Support\Lists\ListDefinition;
use Flux\Flux;
use Livewire\Attributes\Computed;

/**
 * Edit columns, in a list's gear menu: each user ticks the columns they want from those the list offers, and drags them
 * into order, in a modal (<x-arrange-columns-modal />). Their columns are kept on their account (users.table_columns:
 * the columns shown, in order), so they follow them to any device. Until a user picks their own, the list shows its
 * default columns; once they have, a column the list adds later waits under More columns for them to tick. The list's
 * columns are its App\Support\Lists\ListDefinition's. Export, the gear menu's other item, is ExportsList.
 */
trait ArrangesColumns
{
    /** @var list<string> the columns to show, in order, as being set in the modal */
    public array $arranging = [];

    /** @var list<string> the columns ticked in the modal: the same ones as arranging, in any order */
    public array $picked = [];

    /** @return class-string<ListDefinition> */
    abstract protected function listDefinition(): string;

    /** @return array<string, mixed> the list's tab, search, filters and sort, as its ListDefinition::query takes them */
    abstract protected function listFilters(): array;

    /** @return array<string, string> every column users may pick, in the order the modal offers them: key => heading */
    public function arrangeableColumns(): array
    {
        $list = $this->listDefinition();

        return $list::COLUMNS;
    }

    /** @return list<string> the columns shown until a user picks their own, in order */
    public function defaultColumns(): array
    {
        $list = $this->listDefinition();

        return $list::DEFAULT_COLUMNS;
    }

    /** @return list<string> the columns the list shows now, in the user's order: some lists leave one out on a tab */
    #[Computed]
    public function shownColumns(): array
    {
        $list = $this->listDefinition();

        return $list::shown($this->columnOrder, $this->listFilters());
    }

    /** @return list<string> the columns the user shows, in their order */
    #[Computed]
    public function columnOrder(): array
    {
        $list = $this->listDefinition();
        $saved = auth()->user()->table_columns[$list::KEY] ?? null;

        return is_array($saved) ? $this->knownColumns($saved) : $this->defaultColumns();
    }

    public function startArrange(): void
    {
        $this->arranging = $this->picked = $this->columnOrder;
        Flux::modal('arrange-columns')->show();
    }

    /** Set from the browser: only the list's own columns are kept, so the modal can show each. */
    public function updatedArranging(): void
    {
        $this->arranging = $this->picked = $this->knownColumns($this->arranging);
    }

    /** A column ticked joins the end of the shown ones; one unticked leaves them, the others keeping their order. */
    public function updatedPicked(): void
    {
        $picked = $this->knownColumns($this->picked);
        $this->arranging = $this->picked = [
            ...array_values(array_intersect($this->arranging, $picked)),
            ...array_values(array_diff($picked, $this->arranging)),
        ];
    }

    /** A shown column dragged in the modal (wire:sort): $key to $position, counted from 0. */
    public function moveColumn(string $key, int $position): void
    {
        $order = $this->knownColumns($this->arranging);
        if (! in_array($key, $order, true)) {
            return;
        }

        $order = array_values(array_diff($order, [$key]));
        array_splice($order, max(0, min($position, count($order))), 0, [$key]);
        $this->arranging = $this->picked = $order;
    }

    public function resetColumns(): void
    {
        $this->arranging = $this->picked = $this->defaultColumns();
    }

    public function saveColumns(): void
    {
        $list = $this->listDefinition();
        $order = $this->knownColumns($this->arranging);
        $user = auth()->user();
        $saved = $user->table_columns ?? [];

        // The default columns are not kept: a column the list later shows by default then shows for this user too
        if ($order === $this->defaultColumns()) {
            unset($saved[$list::KEY]);
        } else {
            $saved[$list::KEY] = $order;
        }
        $user->update(['table_columns' => $saved ?: null]);

        unset($this->columnOrder, $this->shownColumns);
        Flux::modal('arrange-columns')->close();
        Flux::toast(variant: 'success', text: 'Columns saved.');
    }

    /**
     * @param  array<mixed>  $columns
     * @return list<string> the list's own columns from $columns, each once, in their order
     */
    private function knownColumns(array $columns): array
    {
        return array_values(array_unique(array_intersect(array_filter($columns, 'is_string'), array_keys($this->arrangeableColumns()))));
    }
}
