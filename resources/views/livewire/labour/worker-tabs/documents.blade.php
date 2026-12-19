{{-- Documents tab: the latest document of each type, one row each. Every version is kept (a PLKS per year, each
     passport, a photo per renewal), numbered per type; a type's older versions open in a list of their own. --}}
@php
    $all = $this->documentList();
    $types = \App\Models\WorkerDocument::TYPES;
    $folder = isset($types[$docType]) ? $docType : '';
    $byType = $all->groupBy('type');
    $documents = $byType->get($folder, collect());
    $folderLabel = $folder !== '' ? $types[$folder]['label'] : '';
    // Columns only for what this type holds: numbers for permits, passports and police reports, descriptions when any has one.
    $hasNumbers = $documents->contains(fn ($document) => filled($document->file_no));
    $hasDescriptions = $documents->contains(fn ($document) => filled($document->description));
@endphp

<flux:card variant="muted" body="flush" size="sm">
    <flux:card.header>
        @if ($folder === '')
            <flux:card.heading>Documents</flux:card.heading>
            <div class="card-header-text">
                <flux:text inline>The latest of each type. {{ $all->count() }} {{ Str::plural('document', $all->count()) }} on file.</flux:text>
                <x-info about="the documents">
                    <p>Every version is kept: a work permit for each year, each passport, and a photo with each renewal.</p>
                    <p>Open a type's older versions to see them all, newest first.</p>
                </x-info>
            </div>
        @else
            <flux:breadcrumbs>
                <flux:breadcrumbs.item :href="route('labour.workers.show', ['worker' => $worker, 'tab' => 'documents'])" wire:click.prevent="$set('docType', '')">Documents</flux:breadcrumbs.item>
                <flux:breadcrumbs.item>{{ $folderLabel }}</flux:breadcrumbs.item>
            </flux:breadcrumbs>
            <flux:text class="card-header-text">{{ $documents->count() }} {{ Str::plural('version', $documents->count()) }}, newest first.</flux:text>
        @endif

        @can('edit-module', 'labour')
            <flux:card.actions>
                <flux:button variant="primary" size="sm" icon="upload" :href="route('labour.workers.upload-documents', $worker)" wire:navigate>Upload</flux:button>
            </flux:card.actions>
        @endcan
    </flux:card.header>

    <flux:card.body>
        @if ($folder === '' && $byType->isEmpty())
            <div class="table-empty">
                <flux:heading>No documents yet</flux:heading>
                <flux:text>Upload the passport, work permit, contract and other documents for this worker.</flux:text>
            </div>
        @elseif ($folder === '')
            <flux:table bleed>
                <flux:table.rows>
                    @foreach ($byType as $type => $files)
                        @php
                            $latest = $files->first();
                            $older = $files->count() - 1;
                        @endphp
                        <flux:table.row :key="'doc-latest-'.$type" class="hover-row">
                            {{-- On a phone the date and the older versions go under the name, so the row fits without scrolling --}}
                            <flux:table.cell class="doc-main">
                                <flux:heading>{{ $latest->typeLabel() }}</flux:heading>
                                <flux:text class="text-xs">{{ collect([$latest->code(), $latest->file_no, $latest->description])->filter()->implode(' · ') }}</flux:text>
                                <flux:text class="text-xs sm:hidden">{{ $latest->uploaded_at->format('d M Y') }} · {{ $latest->uploaded_by }}</flux:text>
                                @if ($older)
                                    <flux:button variant="ghost" size="xs" icon:trailing="chevron-right" inset="left" class="mt-1 sm:hidden" wire:click="$set('docType', '{{ $type }}')">
                                        {{ $older }} older {{ Str::plural('version', $older) }}
                                    </flux:button>
                                @endif
                            </flux:table.cell>
                            <flux:table.cell align="end" class="max-sm:hidden">
                                @if ($older)
                                    <flux:button variant="filled" size="xs" icon:trailing="chevron-right" inset="top bottom" wire:click="$set('docType', '{{ $type }}')">
                                        {{ $older }} older {{ Str::plural('version', $older) }}
                                    </flux:button>
                                @endif
                            </flux:table.cell>
                            <flux:table.cell align="end" class="max-sm:hidden">
                                <div class="font-medium tabular-nums">{{ $latest->uploaded_at->format('d M Y') }}</div>
                                <flux:text class="text-xs">{{ $latest->uploaded_by }}</flux:text>
                            </flux:table.cell>
                            <flux:table.cell align="end" class="doc-actions">
                                @include('livewire.labour.worker-tabs.partials.document-actions', ['document' => $latest])
                            </flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        @elseif ($documents->isEmpty())
            <div class="table-empty">
                <flux:heading>No {{ strtolower($folderLabel) }} on file</flux:heading>
                <flux:button size="sm" icon="arrow-left" wire:click="$set('docType', '')">Back to all documents</flux:button>
            </div>
        @else
            <flux:table bleed class="table-compact">
                <flux:table.columns>
                    <flux:table.column>Document</flux:table.column>
                    <flux:table.column>File name</flux:table.column>
                    @if ($hasNumbers)
                        <flux:table.column>Document no.</flux:table.column>
                    @endif
                    @if ($hasDescriptions)
                        <flux:table.column>Description</flux:table.column>
                    @endif
                    <flux:table.column>Uploaded</flux:table.column>
                    <flux:table.column>Uploaded by</flux:table.column>
                    <flux:table.column><span class="sr-only">Actions</span></flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @foreach ($documents as $document)
                        <flux:table.row :key="'doc-'.$document->id" class="hover-row">
                            <flux:table.cell variant="strong">
                                {{ $document->code() }}
                                @if ($document->is_current)
                                    <flux:badge size="sm" color="green" inset="top bottom">Current</flux:badge>
                                @endif
                            </flux:table.cell>
                            <flux:table.cell>{{ $document->file_name }}</flux:table.cell>
                            @if ($hasNumbers)
                                <flux:table.cell>{{ $document->file_no ?? '—' }}</flux:table.cell>
                            @endif
                            @if ($hasDescriptions)
                                <flux:table.cell>{{ $document->description ?? '—' }}</flux:table.cell>
                            @endif
                            <flux:table.cell>{{ $document->uploaded_at->format('d M Y') }}</flux:table.cell>
                            <flux:table.cell>{{ $document->uploaded_by }}</flux:table.cell>
                            <flux:table.cell align="end" class="doc-actions">
                                @include('livewire.labour.worker-tabs.partials.document-actions')
                            </flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        @endif
    </flux:card.body>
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
