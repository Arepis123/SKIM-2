{{-- A gear-menu list's headings after its first column (App\Support\Lists\ListDefinition): the user's columns in their order,
     sortable where the list sorts by them, then the row actions' column, headed by the gear menu: Export and Edit columns.
     list: the ListDefinition class. columns: the columns shown ($this->shownColumns). --}}
@props(['list', 'columns', 'sortBy', 'sortDirection'])

@foreach ($columns as $column)
    @if (isset($list::SORTABLE[$column]))
        <flux:table.column wire:key="head-{{ $column }}" :align="in_array($column, $list::NUMERIC) ? 'end' : 'start'" :sortable="true" :sorted="$sortBy === $column" :direction="$sortDirection" wire:click="sort('{{ $column }}')">{{ $list::COLUMNS[$column] }}</flux:table.column>
    @else
        <flux:table.column wire:key="head-{{ $column }}" :align="in_array($column, $list::NUMERIC) ? 'end' : 'start'">{{ $list::COLUMNS[$column] }}</flux:table.column>
    @endif
@endforeach
<flux:table.column sticky align="end" class="sticky-col">
    <flux:dropdown position="bottom" align="end">
        <flux:button variant="ghost" size="sm" icon="settings" inset="top bottom" aria-label="Table options" />
        <flux:menu>
            <flux:menu.item icon="download" wire:click="export">Export</flux:menu.item>
            <flux:menu.item icon="layout-arrow-down" wire:click="startArrange">Edit columns</flux:menu.item>
        </flux:menu>
    </flux:dropdown>
</flux:table.column>
