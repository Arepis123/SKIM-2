{{--
    Callouts shown together (a record's page: where it stands, FOMEMA, new contracts, done…; a list page's "waiting
    for you" and "due back"; a request in Notifications; a status change's result), stacked so that three
    at once take about the room of one: the first in full, the next two as edges peeking out below it. Resting the
    mouse on it for a moment, focusing or tapping it opens it, and it stays open until the page is loaded again. A single callout shows
    as usual. Each callout is a direct child div.approval-callout; a closed one (x-show) drops out of the stack.
    The stacking is CSS (app.css); resources/js/callout-stack.js keeps it open and counts the "+2 more".
    wire:ignore.self: Livewire's updates leave the stack open (the script adds is-open).
    <x-callout-stack> …callouts… </x-callout-stack>
    Where one view shows different records in turn (a flyout), key it to the record so each starts stacked.
--}}
<div {{ $attributes->class('callout-stack') }} wire:ignore.self x-data="calloutStack"
    x-on:mouseenter="hoverStart" x-on:mouseleave="hoverEnd" x-on:focusin="expand" x-on:click="expand">
    {{ $slot }}
    <button type="button" class="callout-stack-more" x-show="! expanded && more > 0" x-cloak
        x-text="'+' + more + ' more'" x-bind:aria-label="'Show ' + more + ' more ' + (more === 1 ? 'notice' : 'notices')"></button>
</div>
