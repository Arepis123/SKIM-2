{{-- One cell of a stat strip: label, large value, a line of context and an icon (color: blue, violet, teal or amber).
     href: the whole cell links there (the module dashboards link each figure to its list, already filtered). --}}
@props(['label', 'value', 'icon' => null, 'tone' => null, 'color' => null, 'href' => null])

<{{ $href ? 'a' : 'div' }} @if ($href) href="{{ $href }}" wire:navigate @endif {{ $attributes->class(['stat', 'stat-link' => $href]) }}>
    <div class="stat-text">
        <flux:text size="sm">{{ $label }}</flux:text>
        <flux:heading size="lg" class="stat-value tabular">{{ $value }}</flux:heading>
        <flux:text size="sm" :class="'stat-note'.($tone ? ' expiry-'.$tone : '')">{{ $slot }}</flux:text>
    </div>

    @if ($icon)
        <div @class(['stat-icon', 'stat-icon-'.$color => $color])>
            <flux:icon :name="$icon" />
        </div>
    @endif
</{{ $href ? 'a' : 'div' }}>
