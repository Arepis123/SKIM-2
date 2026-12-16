<?php

namespace App\Livewire\Hooks;

use App\Livewire\Concerns\ViewOnlyInModule;
use Livewire\ComponentHook;

/**
 * Keeps a page view only on the server for those Super Admin set to view only in its module, whatever the browser
 * sends: hidden buttons are not enough, since any action can be called directly. See ViewOnlyInModule.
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
        return $this->component instanceof ViewOnlyInModule && ! auth()->user()?->canEdit($this->component->viewOnlyModule());
    }
}
