<?php

namespace App\Livewire\Concerns;

/**
 * A page that both shows and changes a module (a details page, a list with actions on its rows). For those Super
 * Admin set to view only in that module, App\Livewire\Hooks\EnforceViewOnly refuses every action and every change
 * not listed here. Deny by default: a new action is refused to them until it is added as one that only reads.
 */
interface ViewOnlyInModule
{
    /** The module the page belongs to (a User::MODULES key). */
    public function viewOnlyModule(): string;

    /**
     * Actions that only read: opening a panel, sorting, paging, downloading.
     *
     * @return list<string>
     */
    public function viewOnlyActions(): array;

    /**
     * Properties they may change: tabs, filters, searches.
     *
     * @return list<string>
     */
    public function viewOnlyProperties(): array;
}
