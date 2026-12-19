{{-- A document's View, Download and Delete buttons, in the Documents tab's lists. View opens a PDF or image in a new tab;
     Delete is for the one who uploaded it, or a Super Admin. --}}
@if ($document->path)
    @if ($document->viewableType())
        <flux:button variant="ghost" size="sm" icon="eye" inset="top bottom" :href="route('labour.workers.document', [$worker, $document])" target="_blank" aria-label="View {{ $document->file_name }}" />
    @else
        <flux:tooltip content="Download to open this file">
            <flux:button variant="ghost" size="sm" icon="eye" inset="top bottom" disabled aria-label="View {{ $document->file_name }}" />
        </flux:tooltip>
    @endif
    <flux:button variant="ghost" size="sm" icon="download" inset="top bottom" wire:click="downloadDocument({{ $document->id }})" aria-label="Download {{ $document->file_name }}" />
@else
    <flux:tooltip content="Sample document: no file attached">
        <flux:button variant="ghost" size="sm" icon="eye" inset="top bottom" disabled aria-label="View {{ $document->file_name }}" />
    </flux:tooltip>
    <flux:tooltip content="Sample document: no file attached">
        <flux:button variant="ghost" size="sm" icon="download" inset="top bottom" disabled aria-label="Download {{ $document->file_name }}" />
    </flux:tooltip>
@endif
@can('edit-module', 'labour')
    @if ($document->canBeDeletedBy(auth()->user()))
        <flux:button variant="ghost" size="sm" icon="trash" inset="top bottom" wire:click="confirmDelete({{ $document->id }})" aria-label="Delete {{ $document->file_name }}" />
    @else
        {{-- Staff delete only their own uploads; one from before uploads were linked to users, only a Super Admin --}}
        <flux:tooltip :content="$document->uploaded_by_id ? 'Only '.$document->uploaded_by.' or a Super Admin can delete this' : 'Only a Super Admin can delete this'">
            <flux:button variant="ghost" size="sm" icon="trash" inset="top bottom" disabled aria-label="Delete {{ $document->file_name }}" />
        </flux:tooltip>
    @endif
@endcan
