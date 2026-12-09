<?php

namespace App\Livewire\Vdr\Batches;

use Livewire\Attributes\Layout;

/**
 * The batch page on its own, without the sidebar or header, for staff who like it in a browser tab of its own.
 * Opened from the workorder's batches; everything works as on the batch page itself.
 */
#[Layout('layouts.plain')]
class FullPage extends Show
{
    public function render()
    {
        return parent::render()->with('standalone', true);
    }
}
