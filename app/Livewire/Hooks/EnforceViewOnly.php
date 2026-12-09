<?php

namespace App\Livewire\Hooks;

use App\Livewire\Concerns\ViewOnlyForManagement;
use Livewire\ComponentHook;

/**
 * Keeps view-only pages view only on the server, whatever the browser sends: hidden buttons are not
 * enough, since any action can be called directly. See ViewOnlyForManagement.
 */
class EnforceViewOnly extends ComponentHook
{
    public function call($method, $params, $returnEarly)
    {
        if (! $this->viewOnly()) {
            return;
        }

        $allowed = in_array($method, [...$this->component->viewOnlyActions(), '$refresh'], true)
            || ($method === '$set' && in_array($params[0] ?? null, $this->component->viewOnlyProperties(), true));

        abort_unless($allowed, 403, 'View only.');
    }

    public function update($propertyName, $fullPath, $newValue)
    {
        if ($this->viewOnly()) {
            abort_unless(in_array($propertyName, $this->component->viewOnlyProperties(), true), 403, 'View only.');
        }
    }

    private function viewOnly(): bool
    {
        return $this->component instanceof ViewOnlyForManagement && ! auth()->user()?->can('staff');
    }
}
