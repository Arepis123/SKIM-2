{{--
    One notification, as a row you can click (header bell and Notifications page).
    <x-notification-row :notification="$n" wire:click="open('…')" compact />
    compact: the bell's dropdown, where the text is cut to two lines.
--}}
@props(['notification', 'compact' => false])

@php
    $data = $notification->data;
    $unread = $notification->read_at === null;
@endphp

<button type="button" {{ $attributes->class(['notification-row', 'is-unread' => $unread, 'is-compact' => $compact]) }}>
    <div class="notification-icon notification-icon-{{ $data['color'] ?? 'zinc' }}">
        <flux:icon :name="$data['icon'] ?? 'bell'" variant="micro" />
    </div>
    <div class="notification-body">
        <flux:text variant="strong">{{ $data['title'] }}</flux:text>
        <div class="notification-text">
            <flux:text>{{ $data['text'] }}</flux:text>
        </div>
        <flux:text size="sm">{{ $notification->created_at->diffForHumans() }}</flux:text>
    </div>
    @if ($unread)
        <span class="notification-dot"><span class="sr-only">Unread</span></span>
    @endif
</button>
