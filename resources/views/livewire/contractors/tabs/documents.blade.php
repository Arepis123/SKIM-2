{{-- Documents tab --}}
@php $documents = $contractor->documents; @endphp

<flux:card size="sm" class="table-card">
    <div class="card-header">
        <div>
            <flux:heading>Documents</flux:heading>
            <flux:text class="card-header-text">{{ $documents->count() }} {{ Str::plural('document', $documents->count()) }} on file.</flux:text>
        </div>

        @can('staff')
            <flux:modal.trigger name="upload-document">
                <flux:button variant="primary" size="sm" icon="upload">Upload</flux:button>
            </flux:modal.trigger>
        @endcan
    </div>

    <flux:table bleed container:class="directors-table" class="table-compact">
        <flux:table.columns>
            <flux:table.column>Document</flux:table.column>
            <flux:table.column>Type</flux:table.column>
            <flux:table.column align="end">Size</flux:table.column>
            <flux:table.column>Uploaded</flux:table.column>
            <flux:table.column>Uploaded by</flux:table.column>
            <flux:table.column>Status</flux:table.column>
            <flux:table.column><span class="sr-only">Actions</span></flux:table.column>
        </flux:table.columns>

        <flux:table.rows>
            @forelse ($documents as $document)
                <flux:table.row :key="'doc-'.$document->id" class="hover-row">
                    <flux:table.cell variant="strong">
                        <div class="person-cell">
                            {{ $document->name }}
                        </div>
                    </flux:table.cell>
                    <flux:table.cell>{{ $document->typeLabel() }}</flux:table.cell>
                    <flux:table.cell align="end" class="tabular">{{ $document->sizeForHumans() }}</flux:table.cell>
                    <flux:table.cell>{{ $document->uploaded_at->format('d M Y') }}</flux:table.cell>
                    <flux:table.cell>{{ $document->uploaded_by }}</flux:table.cell>
                    <flux:table.cell>
                        <flux:badge size="sm" :color="$document->statusColor()" inset="top bottom">{{ $document->statusLabel() }}</flux:badge>
                    </flux:table.cell>
                    <flux:table.cell align="end">
                        @if ($document->path)
                            <flux:button variant="ghost" size="sm" icon="download" inset="top bottom" wire:click="downloadDocument({{ $document->id }})" aria-label="Download {{ $document->name }}" />
                        @else
                            <flux:tooltip content="Sample document: no file attached">
                                <flux:button variant="ghost" size="sm" icon="download" inset="top bottom" disabled aria-label="Download {{ $document->name }}" />
                            </flux:tooltip>
                        @endif
                    </flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="7">
                        <div class="table-empty">
                            <flux:heading>No documents yet</flux:heading>
                            @can('staff')
                                <flux:text>Upload SSM, CIDB and CLAB certificates for this contractor.</flux:text>
                            @endcan
                        </div>
                    </flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>
</flux:card>

@can('staff')
{{-- Upload document --}}
<flux:modal name="upload-document" class="save-view-modal">
    <form wire:submit="uploadDocument" class="modal-form">
        <div>
            <flux:heading size="lg">Upload document</flux:heading>
            <flux:text class="card-header-text">The document is added as pending until an officer verifies it.</flux:text>
        </div>

        <flux:input wire:model="documentName" label="Document name" placeholder="e.g. CIDB registration certificate" />

        <flux:select wire:model="documentType" variant="listbox" label="Type" placeholder="Choose a type">
            @foreach (\App\Models\ContractorDocument::TYPES as $key => $label)
                <flux:select.option :value="$key">{{ $label }}</flux:select.option>
            @endforeach
        </flux:select>

        <div>
            <flux:file-upload wire:model="documentFile" label="File" accept=".pdf,.jpg,.jpeg,.png">
                <flux:file-upload.dropzone heading="Drop a file or click to browse" text="PDF, JPG or PNG, up to 10 MB" inline with-progress />
            </flux:file-upload>

            @if ($documentFile)
                <flux:file-item class="upload-preview" :heading="$documentFile->getClientOriginalName()" :size="$documentFile->getSize()">
                    <x-slot name="actions">
                        <flux:file-item.remove wire:click="$set('documentFile', null)" />
                    </x-slot>
                </flux:file-item>
            @endif
        </div>

        <div class="modal-actions">
            <flux:modal.close>
                <flux:button variant="ghost">Cancel</flux:button>
            </flux:modal.close>
            <flux:button type="submit" variant="primary">Upload</flux:button>
        </div>
    </form>
</flux:modal>
@endcan
