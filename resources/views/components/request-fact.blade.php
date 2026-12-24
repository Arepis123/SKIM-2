{{-- One fact in an approval request's flyout: a label over its value, two to a row (wide: across the row).
     The slot, when given, is the value as it is (an expiry date, a link); otherwise value, or "—". --}}
@props(['label', 'value' => null, 'wide' => false])

<div @class(['is-wide' => $wide])>
    <flux:text size="sm">{{ $label }}</flux:text>
    @if ($slot->isEmpty())
        <flux:heading>{{ $value ?? '—' }}</flux:heading>
    @else
        {{ $slot }}
    @endif
</div>
