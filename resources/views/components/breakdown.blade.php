{{-- Module dashboards: rows of a label, its count and a bar against the largest; a row with a url links to the list, already filtered.
     rows: list of [label, count, text (optional: the count as shown, e.g. "RM 1,200.00"), url (optional), badge (optional: a status colour, the label shows as that badge, as in the lists)] --}}
@props(['rows' => []])

@php $largest = max([1, ...array_column($rows, 'count')]); @endphp

<div {{ $attributes->class('breakdown') }}>
    @foreach ($rows as $row)
        @php $link = $row['url'] ?? null; @endphp
        <{{ $link ? 'a' : 'div' }} @if ($link) href="{{ $link }}" wire:navigate @endif class="breakdown-row">
            <div class="breakdown-line">
                @if ($row['badge'] ?? null)
                    <flux:badge size="sm" :color="$row['badge']">{{ $row['label'] }}</flux:badge>
                @else
                    <flux:text class="truncate">{{ $row['label'] }}</flux:text>
                @endif
                <flux:text variant="strong" class="tabular">{{ $row['text'] ?? number_format($row['count']) }}</flux:text>
            </div>
            <flux:progress :value="$row['count']" :max="$largest" />
        </{{ $link ? 'a' : 'div' }}>
    @endforeach
</div>
