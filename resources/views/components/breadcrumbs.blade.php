{{--
    Breadcrumbs for submenu pages. Starts at the sidebar menu name (no Home link).
    With the box menu (Settings > Menu) there is no sidebar, so they start at Home instead, and a menu group's name
    links to its boxes on Home.

    <x-breadcrumbs :items="[
        ['label' => 'Contractor'],                                   // menu group (no page of its own)
        ['label' => 'All contractors', 'href' => route('contractors.index')],   // last item = current page
    ]" />
--}}
@props(['items' => []])

@php
    $boxMenu = auth()->user()?->usesBoxMenu();

    if ($boxMenu && count($items) > 1 && empty($items[0]['href']) && ($group = \App\Support\Menu::groupKey($items[0]['label']))) {
        $items[0]['href'] = route('home', ['group' => $group]);
    }

    if ($boxMenu && ($items[0]['label'] ?? null) !== 'Home') {
        array_unshift($items, ['label' => 'Home', 'href' => route('home')]);
    }

    $lastIndex = count($items) - 1;
@endphp

<flux:breadcrumbs {{ $attributes->class('page-breadcrumbs') }}>
    @foreach ($items as $i => $item)
        @if ($i < $lastIndex && ! empty($item['href']))
            <flux:breadcrumbs.item :href="$item['href']" wire:navigate>{{ $item['label'] }}</flux:breadcrumbs.item>
        @else
            <flux:breadcrumbs.item :aria-current="$i === $lastIndex ? 'page' : null">{{ $item['label'] }}</flux:breadcrumbs.item>
        @endif
    @endforeach
</flux:breadcrumbs>
