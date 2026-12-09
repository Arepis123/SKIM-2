<?php

namespace App\Livewire\Concerns;

/**
 * A page Management may open, view only (Contractor details, Labour details); staff use it in full.
 * For anyone who isn't staff, App\Livewire\Hooks\EnforceViewOnly refuses every action and every change
 * not listed here. Deny by default: a new action is staff-only until it is added.
 */
interface ViewOnlyForManagement
{
    /** Actions that only read: opening a panel, sorting, paging, downloading. */
    public function viewOnlyActions(): array;

    /** Properties they may change: tabs, filters, searches. */
    public function viewOnlyProperties(): array;
}
