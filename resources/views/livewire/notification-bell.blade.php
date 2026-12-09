{{-- Header bell: unread count, and the latest notifications in a dropdown --}}
<div wire:poll.30s.visible>
    @php
        $unread = $this->unreadCount;
        $onTeal = auth()->user()->usesBoxMenu(); // the box menu's teal header: light icon (see layouts.app)
    @endphp
    <flux:dropdown position="bottom" align="end">
        <div @class(['bell', 'dark' => $onTeal])>
            <flux:button icon="bell" icon:variant="outline" :variant="$onTeal ? 'ghost' : 'subtle'" size="sm"
                :aria-label="$unread ? 'Notifications, '.$unread.' unread' : 'Notifications'" />
            @if ($unread)
                <span class="bell-count" aria-hidden="true">{{ $unread > 9 ? '9+' : $unread }}</span>
            @endif
        </div>

        <flux:popover class="bell-popover">
            <div class="bell-head">
                <flux:heading>Notifications</flux:heading>
                @if ($unread)
                    <flux:button variant="subtle" size="xs" icon="check-check" wire:click="markAllRead" inset="top bottom right">Mark all as read</flux:button>
                @endif
            </div>

            @if ($pending = $this->pendingApprovals)
                <a href="{{ route('notifications', ['tab' => 'approvals']) }}" wire:navigate class="bell-approvals">
                    <flux:icon.clipboard-check variant="micro" />
                    <flux:text variant="strong">{{ $pending }} {{ Str::plural('approval request', $pending) }} waiting for a decision</flux:text>
                </a>
            @endif

            <div class="bell-list">
                @forelse ($this->latest as $notification)
                    <x-notification-row :notification="$notification" wire:click="open('{{ $notification->id }}')" compact />
                @empty
                    <div class="bell-empty">
                        <flux:icon.bell variant="micro" />
                        <flux:text>You're all caught up.</flux:text>
                    </div>
                @endforelse
            </div>

            <div class="bell-foot">
                <flux:button variant="ghost" size="sm" icon:trailing="chevron-right" :href="route('notifications')" wire:navigate>View all notifications</flux:button>
            </div>
        </flux:popover>
    </flux:dropdown>
</div>
