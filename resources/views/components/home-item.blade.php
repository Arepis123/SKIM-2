{{--
    An application on Home, a link to where it is seen to (App\Support\WorkToDo): what it is and for whom, what is to be
    done or where it waits, and for how long.
    <x-home-item :item="$item" />
--}}
@props(['item'])

<a href="{{ $item['url'] }}" wire:navigate {{ $attributes->class('due-row home-item') }}>
    <div class="notification-icon">
        <flux:icon :name="$item['icon']" variant="micro" />
    </div>
    <div class="due-row-text">
        <flux:text variant="strong" class="truncate">{{ $item['title'] }}</flux:text>
        <flux:text size="sm" class="truncate">{{ $item['text'] }}</flux:text>
        @if ($item['note'])
            <flux:text size="sm">{{ $item['note'] }}</flux:text>
        @endif
    </div>
    <div class="home-item-end">
        <flux:badge size="sm" :color="$item['color']">{{ $item['todo'] }}</flux:badge>
        @if ($item['since'])
            <flux:text size="sm" class="tabular" :title="'Since '.$item['since']->format('d M Y')">{{ \App\Support\WorkToDo::waited($item['since']) }}</flux:text>
        @endif
    </div>
</a>
