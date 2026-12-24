<?php

namespace App\Livewire;

use App\Models\ApprovalRequest;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * The bell in the top header: a count of unread notifications, and the latest few in a dropdown. Not the CEO's, who
 * have Approval requests in the menu instead (ApprovalRequestsMenuItem).
 * Opening one marks it read and shows it in full on the Notifications page. Checks again every 30 s.
 */
class NotificationBell extends Component
{
    public const LATEST = 6;

    #[Computed]
    public function unreadCount(): int
    {
        return auth()->user()->unreadNotifications()->count();
    }

    #[Computed]
    public function latest()
    {
        return auth()->user()->notifications()->latest()->limit(self::LATEST)->get();
    }

    /** Requests waiting for the user's decision, as the approver of the step they wait at. */
    #[Computed]
    public function pendingApprovals(): int
    {
        return ApprovalRequest::waitingForDecisionBy(auth()->user())->count();
    }

    /** The Notifications page read or decided something. */
    #[On('notifications-changed')]
    public function refresh(): void
    {
        unset($this->unreadCount, $this->latest, $this->pendingApprovals);
    }

    public function open(string $id)
    {
        $notification = auth()->user()->notifications()->findOrFail($id);
        $notification->markAsRead();

        return $this->redirectRoute('notifications', ['open' => $notification->id], navigate: true);
    }

    public function markAllRead(): void
    {
        auth()->user()->unreadNotifications->markAsRead();
        unset($this->unreadCount, $this->latest);
    }

    public function render()
    {
        return view('livewire.notification-bell');
    }
}
