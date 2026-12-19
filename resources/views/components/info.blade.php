{{-- "Info": a small link beside a label or a short line, with the longer explanation in a tooltip, so no one has to
     read it to get on. about: what it explains, for screen readers. The slot is the explanation; <p>s for more than one point.
     Not inside a flux:text, which is a <p>: the tooltip is a <div>, so the browser would close the <p> and break it. --}}
@props(['about'])

<flux:tooltip>
    <flux:link as="button" variant="ghost" class="info-link" aria-label="Info on {{ $about }}">Info</flux:link>
    <flux:tooltip.content class="info-tip">{{ $slot }}</flux:tooltip.content>
</flux:tooltip>
