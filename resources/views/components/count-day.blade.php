{{-- A Count Day (VdrProgress): the days from submitted to printed. Coloured only while still waiting, by its age
     (a VdrProgress::AGES key), which screen readers hear too. --}}
@props(['days', 'age' => null])

@php $meta = \App\Support\VdrProgress::AGES[$age] ?? null; @endphp

@if ($meta)
    <flux:badge size="sm" :color="$meta['color']" inset="top bottom" class="tabular" :title="$meta['label']">{{ $days }} {{ str('day')->plural($days) }}<span class="sr-only">, {{ $meta['label'] }}</span></flux:badge>
@else
    <span class="tabular">{{ $days }} {{ str('day')->plural($days) }}</span>
@endif
