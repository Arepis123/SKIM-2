<?php

namespace App\Livewire\Concerns;

use App\Jobs\ExportList;
use App\Models\ActivityLog;
use App\Support\Lists\ListDefinition;
use Flux\Flux;

/**
 * Export, in a list's gear menu: every record the tab, search and filters leave (all pages), in the list's order and
 * with the user's columns (ArrangesColumns, which the page uses too), as a CSV file. Made in the queue (ExportList), as
 * it can take a while: the bell says when it is ready. The page has $search and activeChips(), as list pages do. The
 * Activity Logs say which records, as the bell does.
 */
trait ExportsList
{
    /** @return class-string<ListDefinition> */
    abstract protected function listDefinition(): string;

    /** @return array<string, mixed> the list's tab, search, filters and sort, as its ListDefinition::query takes them */
    abstract protected function listFilters(): array;

    public function export(): void
    {
        $list = $this->listDefinition();
        $count = $list::query($this->listFilters(), auth()->user())->count();

        ExportList::dispatch($list, auth()->id(), $this->listFilters(), $this->shownColumns, $this->exportAbout());
        ActivityLog::recordAction('exported', $list::TITLE.' list: '.$list::counted($count).' (CSV, made in the queue), '.$this->exportAbout(), module: $list::MODULE);
        Flux::toast(text: 'Export started. The bell will tell you when the file is ready to download.');
    }

    /** Which records, for the bell and the Activity Logs: the tab (exportTab), the search and the filters, or "whole list". */
    protected function exportAbout(): string
    {
        $search = trim($this->search);
        $about = array_filter([$this->exportTab(), $search !== '' ? "search “{$search}”" : null, ...array_values($this->activeChips())]);

        return $about ? implode(', ', $about) : 'whole list';
    }

    /** The tab the list is on, for a list with tabs: e.g. "Outsource tab". */
    protected function exportTab(): ?string
    {
        return null;
    }
}
