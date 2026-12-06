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

            @can('staff')
                <flux:modal.trigger name="upload-documents">
                    <flux:button variant="primary" size="sm" icon="upload">Upload</flux:button>
                </flux:modal.trigger>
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
                        @can('staff')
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
                                @can('staff')
                                    <flux:text>Upload the passport, work permit, contract and other documents for this worker.</flux:text>
                                @endcan
                            @endif
                        </div>
                    </flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>
</flux:card>

@can('staff')
{{-- Upload several documents at once (the legacy "Attach Multiple Files") --}}
<flux:modal name="upload-documents" class="w-full max-w-4xl" wire:close="resetUploads">
    <form wire:submit="uploadDocuments" class="modal-form">
        <div>
            <flux:heading size="lg">Upload documents</flux:heading>
            <flux:text class="card-header-text">
                For {{ $worker->name }} · {{ $worker->passport_no }} · {{ $worker->nationality }}. Each file is kept as the next version of its type and renamed, e.g. {{ $worker->passport_no }}-PLKS-{{ ($counts['permit'] ?? 0) + 1 }}.pdf.
                A new work permit (PLKS) or passport also becomes the worker's current permit no. or passport no.; the previous passport no. is kept as the old passport no.
            </flux:text>
        </div>

        <div>
            <flux:file-upload wire:model="incoming" multiple accept=".pdf,.jpg,.jpeg,.png,.webp">
                <flux:file-upload.dropzone heading="Drop files or click to browse" text="PDF, JPG or PNG, up to 10 MB each and {{ \App\Livewire\Labour\WorkerDetails::MAX_UPLOADS }} files at a time" inline with-progress />
            </flux:file-upload>
            <flux:error name="incoming" />
            <flux:error name="incoming.*" />
            <flux:error name="files" />
        </div>

        @if ($files)
            <flux:table class="table-compact">
                <flux:table.columns>
                    <flux:table.column>File</flux:table.column>
                    <flux:table.column>Type</flux:table.column>
                    <flux:table.column>Document no.</flux:table.column>
                    <flux:table.column>Description</flux:table.column>
                    <flux:table.column><span class="sr-only">Remove</span></flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @foreach ($files as $i => $file)
                        @php $rowType = $uploads[$i]['type'] ?? ''; @endphp
                        <flux:table.row :key="'upload-'.$i.'-'.$file->getFilename()">
                            <flux:table.cell>
                                <div class="max-w-48 truncate" title="{{ $file->getClientOriginalName() }}">
                                    <flux:text variant="strong">{{ $file->getClientOriginalName() }}</flux:text>
                                </div>
                                <flux:text size="sm">{{ \Illuminate\Support\Number::fileSize($file->getSize()) }}</flux:text>
                            </flux:table.cell>
                            <flux:table.cell>
                                <div class="w-48">
                                    <flux:select wire:model.live="uploads.{{ $i }}.type" variant="listbox" size="sm">
                                        @foreach ($types as $key => $meta)
                                            <flux:select.option :value="$key">{{ $meta['label'] }}</flux:select.option>
                                        @endforeach
                                    </flux:select>
                                </div>
                            </flux:table.cell>
                            <flux:table.cell>
                                <div class="w-52">
                                    <flux:input wire:model="uploads.{{ $i }}.file_no" size="sm" :disabled="! isset(\App\Models\WorkerDocument::FILE_NO_FIELDS[$rowType])"
                                        :placeholder="match ($rowType) { 'permit' => 'EP + 18 characters', 'passport' => 'Passport no.', default => 'Not applicable' }" />
                                    <flux:error name="uploads.{{ $i }}.file_no" />
                                </div>
                            </flux:table.cell>
                            <flux:table.cell>
                                <div class="w-56">
                                    @if ($rowType === 'other')
                                        {{-- Suggestions for Others; another document can still be typed --}}
                                        <flux:autocomplete wire:model="uploads.{{ $i }}.description" size="sm" placeholder="Specify, e.g. Police Report">
                                            @foreach (\App\Models\WorkerDocument::OTHER_KINDS as $kind)
                                                <flux:autocomplete.item>{{ $kind }}</flux:autocomplete.item>
                                            @endforeach
                                        </flux:autocomplete>
                                    @else
                                        <flux:input wire:model="uploads.{{ $i }}.description" size="sm" placeholder="Optional" />
                                    @endif
                                    <flux:error name="uploads.{{ $i }}.description" />
                                </div>
                            </flux:table.cell>
                            <flux:table.cell align="end">
                                <flux:button variant="ghost" size="sm" icon="x" inset="top bottom" wire:click="removeUpload({{ $i }})" aria-label="Remove {{ $file->getClientOriginalName() }}" />
                            </flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        @endif

        <div class="modal-actions">
            @if ($files)
                <flux:button variant="ghost" wire:click="resetUploads">Reset all</flux:button>
            @endif
            <flux:modal.close>
                <flux:button variant="ghost">Cancel</flux:button>
            </flux:modal.close>
            <flux:button type="submit" variant="primary" :disabled="! $files">
                Upload {{ count($files) ?: '' }} {{ Str::plural('document', count($files) ?: 2) }}
            </flux:button>
        </div>
    </form>
</flux:modal>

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
@endcan
