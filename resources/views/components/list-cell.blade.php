{{-- A gear-menu list's plain cell: the record's value in the column as text (ListDefinition::value), numbers right-aligned.
     Columns with badges or links have their own cells in the list's table. --}}
@props(['list', 'record', 'column'])

@php
    $numeric = in_array($column, $list::NUMERIC);
    $value = $list::value($record, $column, 'd M Y');
@endphp

<flux:table.cell wire:key="{{ $record->id }}-{{ $column }}" :align="$numeric ? 'end' : 'start'" @class(['tabular' => $numeric, 'cell-wrap' => is_string($value) && mb_strlen($value) > 40])>{{ is_int($value) ? number_format($value) : ($value ?? '—') }}</flux:table.cell>
