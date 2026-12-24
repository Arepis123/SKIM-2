<?php

namespace App\Livewire;

use App\Models\ApprovalRequest;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * The CEO's Approval requests in the sidebar, in place of the header's bell (App\Support\Menu): the Notifications page,
 * which is their approval list alone, with the requests waiting for their decision as its badge, checked again every
 * 30 s and when the page decides something.
 */
class ApprovalRequestsMenuItem extends Component
{
    /** Whether this is the page: worked out once, as a check every 30 s is not that page's request. */
    #[Locked]
    public bool $current = false;

    #[Computed]
    public function waiting(): int
    {
        return ApprovalRequest::waitingForDecisionBy(auth()->user())->count();
    }

    /** The Notifications page decided something. */
    #[On('notifications-changed')]
    public function refresh(): void
    {
        unset($this->waiting);
    }

    public function render(): View
    {
        return view('livewire.approval-requests-menu-item');
    }
}
