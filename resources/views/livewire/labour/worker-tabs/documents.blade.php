{{-- Documents tab: every version is kept (a PLKS per year, each passport, a photo per renewal), numbered per type --}}
@php
    $all = $this->documentList();
    $counts = $all->countBy('type');
    $documents = $docType !== '' ? $all->where('type', $docType)->values() : $all;
    $types = \App\Models\WorkerDocument::TYPES;
@endphp

<flux:card size="sm" class="table-card">
    <div class="card-header">
        <div>
            <flux:heading>Documents</flux:heading>
            <flux:text class="card-header-text">
                {{ $all->count() }} {{ Str::plural('document', $all->count()) }} on file. Every version is kept: a work permit for each year, each passport, and a photo with each renewal.
            </flux:text>
        </div>

        <div class="flex items-center gap-2">
            <div class="w-56">
                <flux:select wire:model.live="docType" variant="listbox" size="sm" placeholder="All types" clearable>
                    @foreach ($types as $key => $meta)
                        <flux:select.option :value="$key">{{ $meta['label'] }} ({{ $counts[$key] ?? 0 }})</flux:select.option>
                    @endforeach
                </flux:select>
            </div>

            @can('edit-module', 'labour')
                <flux:button variant="primary" size="sm" icon="upload" :href="route('labour.workers.upload-documents', $worker)" wire:navigate>Upload</flux:button>
            @endcan
        </div>
    </div>

    <flux:table bleed container:class="directors-table" class="table-compact">
        <flux:table.columns>
            <flux:table.column>Document</flux:table.column>
            <flux:table.column>File name</flux:table.column>
            <flux:table.column>Document no.</flux:table.column>
            <flux:table.column>Description</flux:table.column>
            <flux:table.column>Uploaded</flux:table.column>
            <flux:table.column>Uploaded by</flux:table.column>
            <flux:table.column><span class="sr-only">Actions</span></flux:table.column>
        </flux:table.columns>

        <flux:table.rows>
            @forelse ($documents as $document)
                <flux:table.row :key="'doc-'.$document->id" class="hover-row">
                    <flux:table.cell variant="strong">
                        {{ $document->typeLabel() }}
                        @if ($document->is_current)
                            <flux:badge size="sm" color="green" inset="top bottom">Current</flux:badge>
                        @endif
                    </flux:table.cell>
                    <flux:table.cell>{{ $document->file_name }}</flux:table.cell>
                    <flux:table.cell>{{ $document->file_no ?? '—' }}</flux:table.cell>
                    <flux:table.cell>{{ $document->description ?? '—' }}</flux:table.cell>
                    <flux:table.cell>{{ $document->uploaded_at->format('d M Y') }}</flux:table.cell>
                    <flux:table.cell>{{ $document->uploaded_by }}</flux:table.cell>
                    <flux:table.cell align="end">
                        @if ($document->path)
                            <flux:button variant="ghost" size="sm" icon="download" inset="top bottom" wire:click="downloadDocument({{ $document->id }})" aria-label="Download {{ $document->file_name }}" />
                        @else
                            <flux:tooltip content="Sample document: no file attached">
                                <flux:button variant="ghost" size="sm" icon="download" inset="top bottom" disabled aria-label="Download {{ $document->file_name }}" />
                            </flux:tooltip>
                        @endif
                        @can('edit-module', 'labour')
                            <flux:button variant="ghost" size="sm" icon="trash" inset="top bottom" wire:click="confirmDelete({{ $document->id }})" aria-label="Delete {{ $document->file_name }}" />
                        @endcan
                    </flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="7">
                        <div class="table-empty">
                            @if ($docType !== '')
                                <flux:heading>No {{ strtolower($types[$docType]['label'] ?? 'documents') }} on file</flux:heading>
                                <flux:button size="sm" wire:click="$set('docType', '')">Show all types</flux:button>
                            @else
                                <flux:heading>No documents yet</flux:heading>
                                <flux:text>Upload the passport, work permit, contract and other documents for this worker.</flux:text>
                            @endif
                        </div>
                    </flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>
</flux:card>

{{-- Delete a document --}}
<flux:modal name="delete-document" class="save-view-modal">
    @if ($deletingId && ($deleting = $worker->documents->firstWhere('id', $deletingId)))
        <div class="modal-form">
            <div>
                <flux:heading size="lg">Delete {{ $deleting->file_name }}?</flux:heading>
                <flux:text class="card-header-text">
                    {{ $deleting->typeLabel() }} ({{ $deleting->code() }}), uploaded {{ $deleting->uploaded_at->format('d M Y') }} by {{ $deleting->uploaded_by }}. This cannot be undone.
                </flux:text>
            </div>

            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="ghost">Cancel</flux:button>
                </flux:modal.close>
                <flux:button variant="danger" wire:click="deleteDocument">Delete</flux:button>
            </div>
        </div>
    @endif
</flux:modal>
