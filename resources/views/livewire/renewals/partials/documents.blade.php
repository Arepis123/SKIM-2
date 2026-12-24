{{-- A renewal's Documents tab, PLKS or outsource (KeepsRenewalDocuments): documents uploaded to it, each for it only or for
     some of its workers too, then on their records as well. A PLKS renewal is the contractor's application; an outsource
     renewal is CLAB's own. Locked once marked as done, and for those with Renewal view only. --}}
@php
    $of = $this->documentsOf();
    $documentsLocked = $renewal->isDone() || ! auth()->user()->can('edit-module', 'renewal');
    $documents = $renewal->documents;
    $documentWorkers = $renewal->workers;
@endphp
<flux:card size="sm" class="table-card">
    <div class="card-header">
        <div>
            <flux:heading>{{ ucfirst($of) }} documents</flux:heading>
            <flux:text class="card-header-text">
                Documents uploaded for this {{ $of }}: letters, scans, receipts and the like. One for some of its workers is on their records too, in their Documents tab.
            </flux:text>
        </div>
        @unless ($documentsLocked)
            <flux:modal.trigger name="renewal-documents-upload">
                <flux:button size="sm">Upload</flux:button>
            </flux:modal.trigger>
        @endunless
    </div>

    <flux:table bleed container:class="directors-table" class="table-compact">
        <flux:table.columns>
            <flux:table.column>File name</flux:table.column>
            <flux:table.column>Description</flux:table.column>
            <flux:table.column>For</flux:table.column>
            <flux:table.column>Uploaded by</flux:table.column>
            <flux:table.column>Uploaded</flux:table.column>
            <flux:table.column><span class="sr-only">Actions</span></flux:table.column>
        </flux:table.columns>

        <flux:table.rows>
            @forelse ($documents as $document)
                @php $onRecords = $document->workerDocuments; @endphp
                <flux:table.row :key="'renewal-doc-'.$document->id" class="hover-row">
                    <flux:table.cell class="cell-wrap">
                        <flux:text variant="strong">{{ $document->file_name }}</flux:text>
                        <flux:text size="sm">{{ $document->extension() }} · {{ $document->sizeForHumans() }}</flux:text>
                    </flux:table.cell>
                    <flux:table.cell class="cell-wrap">{{ $document->description ?? '—' }}</flux:table.cell>
                    <flux:table.cell class="cell-wrap">
                        @if ($onRecords->isEmpty())
                            <flux:text>This {{ $of }}</flux:text>
                        @else
                            <flux:text>{{ $onRecords->pluck('worker.name')->filter()->join(', ', ' and ') }}</flux:text>
                            <flux:text size="sm">On their records as {{ $onRecords->first()->typeLabel() }}</flux:text>
                        @endif
                    </flux:table.cell>
                    <flux:table.cell>{{ $document->uploaded_by }}</flux:table.cell>
                    <flux:table.cell class="tabular">{{ $document->uploaded_at->format('d M Y') }}</flux:table.cell>
                    <flux:table.cell align="end">
                        <flux:button variant="ghost" size="sm" icon="download" inset="top bottom" wire:click="downloadDocument({{ $document->id }})" aria-label="Download {{ $document->file_name }}" />
                        @if (! $documentsLocked && $document->canBeDeletedBy(auth()->user()))
                            <flux:button variant="ghost" size="sm" icon="trash" inset="top bottom" wire:click="confirmDeleteDocument({{ $document->id }})" aria-label="Delete {{ $document->file_name }}" />
                        @endif
                    </flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="6">
                        <div class="table-empty">
                            <flux:heading>No documents uploaded for this {{ $of }}</flux:heading>
                            <flux:text>Upload PDFs, scans or photos, up to {{ $this::MAX_UPLOADS }} at a time.</flux:text>
                        </div>
                    </flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>
</flux:card>

{{-- Upload several documents at once, each for the renewal only or for some of its workers too --}}
<flux:modal name="renewal-documents-upload" class="w-full max-w-3xl" wire:close="resetFiles">
    <form wire:submit="uploadDocuments" class="modal-form">
        <div>
            <flux:heading size="lg">Upload {{ $of }} documents</flux:heading>
            <div class="card-header-text">
                <flux:text inline>Each file keeps its name. For each, say whether it is for this {{ $of }} only, or for some of its workers too.</flux:text>
                <x-info about="documents for workers">
                    <p>A document for workers goes on each one's record too, in their Documents tab, as the type you choose: their work permit (PLKS), passport or medical, say.</p>
                    <p>Only a PDF or an image goes on a worker's record. Word and Excel files are for the {{ $of }} only.</p>
                    <p>Deleting it from the {{ $of }} later keeps it on their records.</p>
                </x-info>
            </div>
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
            <div class="item-list upload-list">
                @foreach ($files as $i => $file)
                    @php $name = $file->getClientOriginalName(); @endphp
                    <div class="item-row" wire:key="renewal-upload-{{ $i }}-{{ $file->getFilename() }}">
                        <div class="item-row-text upload-row">
                            <div class="upload-row-head">
                                <div class="min-w-0">
                                    <div class="truncate" title="{{ $name }}"><flux:text variant="strong">{{ $name }}</flux:text></div>
                                    <flux:text size="sm">{{ \Illuminate\Support\Number::fileSize($file->getSize()) }}</flux:text>
                                </div>
                                <flux:button variant="ghost" size="sm" icon="x" inset="top bottom" wire:click="dropFile({{ $i }})" aria-label="Remove {{ $name }}" />
                            </div>

                            {{-- Who it is for first, on a row of its own: the two choices need the width --}}
                            <div class="form-grid">
                                <div class="span-2">
                                    <flux:radio.group wire:model.live="fileFor.{{ $i }}" variant="segmented" size="sm" label="For">
                                        @foreach ($this->documentFor() as $key => $label)
                                            <flux:radio :value="$key" :label="$label" :disabled="$key === 'workers' && ! \App\Models\RenewalDocument::suitsWorkerRecord($name)" />
                                        @endforeach
                                    </flux:radio.group>
                                </div>
                                <div class="span-2">
                                    <flux:input wire:model="fileNotes.{{ $i }}" size="sm" label="Description" placeholder="Optional, e.g. Receipt for the levy" />
                                </div>
                            </div>

                            @if (($fileFor[$i] ?? null) === 'workers')
                                <div class="form-grid">
                                    <div class="span-2">
                                        <flux:pillbox wire:model="fileWorkers.{{ $i }}" multiple searchable size="sm" label="Workers" placeholder="Choose the workers it is for" search:placeholder="Search name or passport no.">
                                            @foreach ($documentWorkers as $worker)
                                                <flux:pillbox.option :value="(string) $worker->id">{{ $worker->name }} ({{ $worker->passport_no }})</flux:pillbox.option>
                                            @endforeach
                                        </flux:pillbox>
                                    </div>
                                    <flux:select wire:model="fileTypes.{{ $i }}" variant="listbox" size="sm" label="On their records as">
                                        @foreach (\App\Models\WorkerDocument::TYPES as $key => $type)
                                            <flux:select.option :value="$key">{{ $type['label'] }}</flux:select.option>
                                        @endforeach
                                    </flux:select>
                                </div>
                            @endif

                            <flux:error name="fileNotes.{{ $i }}" />
                            <flux:error name="fileFor.{{ $i }}" />
                            <flux:error name="fileWorkers.{{ $i }}" />
                            <flux:error name="fileWorkers.{{ $i }}.*" />
                            <flux:error name="fileTypes.{{ $i }}" />
                        </div>
                    </div>
                @endforeach
            </div>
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

{{-- Delete a document from the renewal: the workers' records keep theirs --}}
<flux:modal name="renewal-documents-delete" class="save-view-modal">
    @if ($deletingDocumentId && ($deleting = $documents->firstWhere('id', $deletingDocumentId)))
        @php $keptBy = $deleting->workerDocuments->pluck('worker.name')->filter()->unique(); @endphp
        <div class="modal-form">
            <div>
                <flux:heading size="lg">Delete {{ $deleting->file_name }}?</flux:heading>
                <flux:text class="card-header-text">
                    Uploaded {{ $deleting->uploaded_at->format('d M Y') }} by {{ $deleting->uploaded_by }}. This cannot be undone; the tracking log keeps a note of it.
                    @if ($keptBy->isNotEmpty())
                        It stays on the record of {{ $keptBy->join(', ', ' and ') }}.
                    @endif
                </flux:text>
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
