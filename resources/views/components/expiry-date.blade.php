{{-- Expiry date: red when expired, amber within 60 days, "—" when none.
     prefix=false hides the word "Expired" when the badge above already says it.
     field: the value of a card field (label + heading), so it reads like the other values. --}}
@props(['date' => null, 'prefix' => true, 'field' => false])

@php
    $tone = \App\Models\Contractor::expiryTone($date);
    $title = $tone === 'expired' ? 'Expired' : ($tone === 'soon' ? 'Expires within 60 days' : null);
@endphp

@if ($field)
    <flux:heading>
        <span @class(['tabular', 'expiry-'.$tone => $tone]) @if ($title) title="{{ $title }}" @endif>
            @if ($date)
                @if ($tone === 'expired' && $prefix) Expired @endif {{ $date->format('d M Y') }}
            @else
                —
            @endif
        </span>
    </flux:heading>
@else
    <flux:text :class="'expiry-date tabular'.($tone ? ' expiry-'.$tone : '')" :title="$title">
        @if ($date)
            @if ($tone === 'expired' && $prefix) Expired @endif {{ $date->format('d M Y') }}
        @else
            —
        @endif
    </flux:text>
@endif
