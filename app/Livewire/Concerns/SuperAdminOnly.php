<?php

namespace App\Livewire\Concerns;

use Illuminate\Support\Facades\Gate;

/**
 * For Super Admin pages (Configuration): checked on every request, the first render and each action alike, since
 * any action can be called directly, whatever the route allowed.
 */
trait SuperAdminOnly
{
    public function bootSuperAdminOnly(): void
    {
        Gate::authorize('super-admin');
    }
}
