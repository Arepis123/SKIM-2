{{-- Labour > All labours > Labour details > Upload documents: several at once (the legacy "Attach Multiple Files") --}}
<div class="list-page">
    @php
        $types = \App\Models\WorkerDocument::TYPES;
        $backUrl = route('labour.workers.show', ['worker' => $worker, 'tab' => 'documents']);
    @endphp

    <x-breadcrumbs :items="[
        ['label' => 'Labour'],
        ['label' => 'All labours', 'href' => route('labour.workers')],
        ['label' => 'Labour details', 'href' => $backUrl],
        ['label' => 'Upload documents'],
    ]" />

    <div>
        <flux:heading size="xl" level="1">Upload documents</flux:heading>
        <div class="identity-line">
            <flux:text variant="strong">{{ $worker->name }}</flux:text>
            <flux:text class="identity-sep" aria-hidden="true">·</flux:text>
            <flux:text variant="strong">{{ $worker->passport_no }}</flux:text>
            <flux:text class="identity-sep" aria-hidden="true">·</flux:text>
            <flux:text>{{ $worker->nationality }}</flux:text>
            <flux:text class="identity-sep" aria-hidden="true">·</flux:text>
            <flux:text>{{ $worker->contractor->name }}</flux:text>
        </div>
    </div>

    <form wire:submit="submit" class="application-form">
        <flux:card size="sm">
            <flux:heading>Files</flux:heading>
            <flux:text class="card-header-text">
                Each file is kept as the next version of its type and renamed, e.g. {{ $worker->passport_no }}-PLKS-{{ ($counts['permit'] ?? 0) + 1 }}.pdf.
                A new work permit (PLKS) or passport also becomes the worker's current permit no. or passport no.; the previous passport no. is kept as the old passport no.
            </flux:text>

            <div class="card-form">
                <flux:file-upload wire:model="incoming" multiple accept=".pdf,.jpg,.jpeg,.png,.webp">
                    <flux:file-upload.dropzone heading="Drop files or click to browse" text="PDF, JPG or PNG, up to 10 MB each and {{ $this::MAX_UPLOADS }} files at a time" inline with-progress />
                </flux:file-upload>
                <flux:error name="incoming" />
                <flux:error name="incoming.*" />
                <flux:error name="files" />
            </div>
        </flux:card>

        @if ($files)
            <flux:card size="sm" class="table-card">
                <div class="card-header">
                    <div>
                        <flux:heading>{{ count($files) }} {{ Str::plural('file', count($files)) }} to upload</flux:heading>
                        <flux:text class="card-header-text">The type is guessed from the file name: check it. A PLKS, a passport and a police report need their no.</flux:text>
                    </div>
                    <flux:button variant="ghost" size="sm" icon="undo-2" wire:click="resetUploads">Reset all</flux:button>
                </div>

                <flux:table bleed container:class="directors-table" class="table-compact">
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
                                    <div class="max-w-60 truncate" title="{{ $file->getClientOriginalName() }}">
                                        <flux:text variant="strong">{{ $file->getClientOriginalName() }}</flux:text>
                                    </div>
                                    <flux:text size="sm">{{ \Illuminate\Support\Number::fileSize($file->getSize()) }}</flux:text>
                                </flux:table.cell>
                                <flux:table.cell class="stage-date-cell">
                                    <flux:select wire:model.live="uploads.{{ $i }}.type" variant="listbox" size="sm" :aria-label="'Type of '.$file->getClientOriginalName()">
                                        @foreach ($types as $key => $meta)
                                            <flux:select.option :value="$key">{{ $meta['label'] }}</flux:select.option>
                                        @endforeach
                                    </flux:select>
                                </flux:table.cell>
                                <flux:table.cell class="stage-entry-cell">
                                    <flux:input wire:model="uploads.{{ $i }}.file_no" size="sm" :disabled="! isset(\App\Models\WorkerDocument::FILE_NO_HINTS[$rowType])"
                                        :placeholder="\App\Models\WorkerDocument::FILE_NO_HINTS[$rowType] ?? 'Not applicable'" :aria-label="'Document no. of '.$file->getClientOriginalName()" />
                                    <flux:error name="uploads.{{ $i }}.file_no" />
                                </flux:table.cell>
                                <flux:table.cell class="stage-entry-cell">
                                    @if ($rowType === 'other')
                                        {{-- Suggestions for Others; another document can still be typed --}}
                                        <flux:autocomplete wire:model="uploads.{{ $i }}.description" size="sm" placeholder="Specify, e.g. Visa" :aria-label="'What '.$file->getClientOriginalName().' is'">
                                            @foreach (\App\Models\WorkerDocument::OTHER_KINDS as $kind)
                                                <flux:autocomplete.item>{{ $kind }}</flux:autocomplete.item>
                                            @endforeach
                                        </flux:autocomplete>
                                    @else
                                        <flux:input wire:model="uploads.{{ $i }}.description" size="sm" placeholder="Optional" :aria-label="'Description of '.$file->getClientOriginalName()" />
                                    @endif
                                    <flux:error name="uploads.{{ $i }}.description" />
                                </flux:table.cell>
                                <flux:table.cell align="end">
                                    <flux:button variant="ghost" size="sm" icon="x" inset="top bottom" wire:click="removeUpload({{ $i }})" aria-label="Remove {{ $file->getClientOriginalName() }}" />
                                </flux:table.cell>
                            </flux:table.row>
                        @endforeach
                    </flux:table.rows>
                </flux:table>
            </flux:card>
        @endif

        <div class="settings-actions">
            <flux:button variant="ghost" :href="$backUrl" wire:navigate>Cancel</flux:button>
            <flux:button type="submit" variant="primary" icon="upload" :disabled="! $files">
                Upload {{ count($files) ?: '' }} {{ Str::plural('document', count($files) ?: 2) }}
            </flux:button>
        </div>
    </form>
</div>
