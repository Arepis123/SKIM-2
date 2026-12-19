{{-- In the filter bar while the list is filtered by a colour: "Remove Red from these 37" opens x-remove-tag-modal.
     tag: the colour filtered by; total: how many records the list shows, on every page. --}}
@props(['tag', 'total'])

@php $name = \App\Models\Tag::COLORS[$tag] ?? null; @endphp
@if ($name && $total)
    <flux:modal.trigger name="remove-tag">
        <flux:button icon="tag">Remove {{ $name }} from {{ $total === 1 ? 'this one' : 'these '.$total }}</flux:button>
    </flux:modal.trigger>
@endif
