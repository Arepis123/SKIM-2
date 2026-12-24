{{-- Documents (KeepsVdrDocuments, KeepsLocalTransferDocuments): files kept on this workorder, batch or transfer. Needs $documents
     (newest first) and $what ("workorder", "batch" or "transfer"). $module: whose edit right adds and deletes them (default VDR).
     $about: what goes here, under the heading. $locked: marked as done (CanBeMarkedDone), so none added or deleted; nor by
     those with the module view only (Super Admin > Users). --}}
@php $locked = ($locked ?? false) || ! auth()->user()->can('edit-module', $module ?? 'vdr'); @endphp
<flux:card size="sm" class="table-card">
    <div class="card-header">
        <div>
            <flux:heading>{{ ucfirst($what) }} documents</flux:heading>
            <flux:text class="card-header-text">
                @if (isset($about))
                    {{ $about }}
                @elseif ($what === 'batch')
                    Documents for this batch only: biodata, receipts, e-visa notes and the like.
                @else
                    The workorder's own documents, such as the quota approval letter. Each batch keeps its own.
                @endif
            </flux:text>
        </div>
        @unless ($locked)
            <flux:modal.trigger name="documents-upload">
                <flux:button size="sm">Upload</flux:button>
            </flux:modal.trigger>
        @endunless
    </div>

    <flux:table bleed container:class="directors-table" class="table-compact">
        <flux:table.columns>
            <flux:table.column>File name</flux:table.column>
            <flux:table.column>Description</flux:table.column>
            <flux:table.column>Uploaded by</flux:table.column>
            <flux:table.column>Uploaded</flux:table.column>
            <flux:table.column><span class="sr-only">Actions</span></flux:table.column>
        </flux:table.columns>

        <flux:table.rows>
            @forelse ($documents as $document)
                <flux:table.row :key="'doc-'.$document->id" class="hover-row">
                    <flux:table.cell class="cell-wrap">
                        <flux:text variant="strong">{{ $document->file_name }}</flux:text>
                        <flux:text size="sm">{{ $document->extension() }} · {{ $document->sizeForHumans() }}</flux:text>
                    </flux:table.cell>
                    <flux:table.cell class="cell-wrap">{{ $document->description ?? '—' }}</flux:table.cell>
                    <flux:table.cell>{{ $document->uploaded_by }}</flux:table.cell>
                    <flux:table.cell class="tabular">{{ $document->uploaded_at->format('d M Y') }}</flux:table.cell>
                    <flux:table.cell align="end">
                        @if ($document->path)
                            <flux:button variant="ghost" size="sm" icon="download" inset="top bottom" wire:click="downloadDocument({{ $document->id }})" aria-label="Download {{ $document->file_name }}" />
                        @else
                            <flux:tooltip content="Sample document: no file attached">
                                <flux:button variant="ghost" size="sm" icon="download" inset="top bottom" disabled aria-label="Download {{ $document->file_name }}" />
                            </flux:tooltip>
                        @endif
                        @unless ($locked)
                            <flux:button variant="ghost" size="sm" icon="trash" inset="top bottom" wire:click="confirmDeleteDocument({{ $document->id }})" aria-label="Delete {{ $document->file_name }}" />
                        @endunless
                    </flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="5">
                        <div class="table-empty">
                            <flux:heading>No documents uploaded for this {{ $what }}</flux:heading>
                            <flux:text>Upload PDFs, scans or photos, up to {{ $this::MAX_UPLOADS }} at a time.</flux:text>
                        </div>
                    </flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>
</flux:card>

{{-- Upload several documents at once --}}
<flux:modal name="documents-upload" class="w-full max-w-3xl" wire:close="resetFiles">
    <form wire:submit="uploadDocuments" class="modal-form">
        <div>
            <flux:heading size="lg">Upload {{ $what }} documents</flux:heading>
            <flux:text class="card-header-text">Each file keeps its name. Add what it is if the name doesn't say.</flux:text>
        </div>

        <div>
            <flux:file-upload wire:model="incoming" multiple accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx,.xls,.xlsx">
                <flux:file-upload.dropzone heading="Drop files or click to browse" text="PDF, images, Word or Excel, up to 10 MB each and {{ $this::MAX_UPLOADS }} files at a time" inline with-progress />
            </flux:file-upload>
            <flux:error name="incoming" />
            <flux:error name="incoming.*" />
            <flux:error name="files" />
        </div>

        @if ($files)
            <flux:table class="table-compact">
                <flux:table.columns>
                    <flux:table.column>File</flux:table.column>
                    <flux:table.column>Description</flux:table.column>
                    <flux:table.column><span class="sr-only">Remove</span></flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @foreach ($files as $i => $file)
                        <flux:table.row :key="'upload-'.$i.'-'.$file->getFilename()">
                            <flux:table.cell>
                                <div class="max-w-64 truncate" title="{{ $file->getClientOriginalName() }}">
                                    <flux:text variant="strong">{{ $file->getClientOriginalName() }}</flux:text>
                                </div>
                                <flux:text size="sm">{{ \Illuminate\Support\Number::fileSize($file->getSize()) }}</flux:text>
                            </flux:table.cell>
                            <flux:table.cell>
                                <div class="w-64">
                                    <flux:input wire:model="fileNotes.{{ $i }}" size="sm" placeholder="Optional, e.g. E-visa note" aria-label="Description of {{ $file->getClientOriginalName() }}" />
                                    <flux:error name="fileNotes.{{ $i }}" />
                                </div>
                            </flux:table.cell>
                            <flux:table.cell align="end">
                                <flux:button variant="ghost" size="sm" icon="x" inset="top bottom" wire:click="dropFile({{ $i }})" aria-label="Remove {{ $file->getClientOriginalName() }}" />
                            </flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        @endif

        <div class="modal-actions">
            <flux:modal.close>
                <flux:button variant="filled">Cancel</flux:button>
            </flux:modal.close>
            <flux:button type="submit" variant="primary" :disabled="! $files">
                Upload {{ count($files) ?: '' }} {{ Str::plural('document', count($files) ?: 2) }}
            </flux:button>
        </div>
    </form>
</flux:modal>

{{-- Delete a document --}}
<flux:modal name="documents-delete" class="save-view-modal">
    @if ($deletingDocumentId && ($deleting = $documents->firstWhere('id', $deletingDocumentId)))
        <div class="modal-form">
            <div>
                <flux:heading size="lg">Delete {{ $deleting->file_name }}?</flux:heading>
                <flux:text class="card-header-text">Uploaded {{ $deleting->uploaded_at->format('d M Y') }} by {{ $deleting->uploaded_by }}. This cannot be undone; the tracking log keeps a note of it.</flux:text>
            </div>

            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="filled">Cancel</flux:button>
                </flux:modal.close>
                <flux:button variant="danger" wire:click="deleteDocument">Delete</flux:button>
            </div>
        </div>
    @endif
</flux:modal>
