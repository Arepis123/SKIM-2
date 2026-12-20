{{-- One report cell (App\Support\Reports\Report::cells): text, a figure, a date, a link, an expiry date or a badge --}}
@php
    $value = \App\Support\Reports\Report::value($cell);
    $tone = \App\Support\Reports\Report::expiryTone($cell);
@endphp

@if ($value === null || $value === '')
    <span class="report-none">—</span>
@elseif (isset($cell['color']))
    <flux:badge size="sm" inset="top bottom" :color="$cell['color']">{{ \App\Support\Reports\Report::printed($cell) }}</flux:badge>
@elseif (isset($cell['href']))
    <flux:link :href="$cell['href']" variant="ghost" wire:navigate>{{ \App\Support\Reports\Report::printed($cell) }}</flux:link>
@else
    <span @class(['tabular' => ! is_string($value), 'expiry-'.$tone => $tone]) @if ($tone) title="{{ $tone === 'expired' ? 'Expired' : 'Expires within 60 days' }}" @endif>{{ \App\Support\Reports\Report::printed($cell) }}</span>
@endif
