{{-- Labour > All labours > Labour details > Upload documents: several at once (the legacy "Attach Multiple Files") --}}
<div class="list-page">
    @php
        $types = \App\Models\WorkerDocument::TYPES;
        $backUrl = route('labour.workers.show', ['worker' => $worker, 'tab' => 'documents']);
    @endphp

    <x-breadcrumbs :items="[
        ['label' => 'Labour'],
        ['label' => 'All Labours', 'href' => route('labour.workers')],
        ['label' => 'Labour Details', 'href' => $backUrl],
        ['label' => 'Upload Documents'],
    ]" />

    <div>
        <flux:heading size="xl" level="1">Upload Documents</flux:heading>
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
                A PLKS or passport with a different no. also changes the worker's permit no. or passport no.: you'll be asked whether it is a new one or corrects the no. on record.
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
                    <flux:button variant="filled" size="sm" wire:click="resetUploads">Reset all</flux:button>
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
                                    <flux:input wire:model.live.blur="uploads.{{ $i }}.file_no" size="sm" :disabled="! isset(\App\Models\WorkerDocument::FILE_NO_HINTS[$rowType])"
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

        {{-- A no. that changes the worker's: a new passport or permit (with its expiry), kept among the past ones once
             replaced, or a mistake put right in place, as on Edit Worker --}}
        @if ($toChoose)
            <flux:card size="sm">
                <flux:heading>Passport and permit</flux:heading>
                <flux:text class="card-header-text">These uploads change the worker's no. on record. Say for each whether it is a new one or corrects a mistake.</flux:text>

                @foreach ($toChoose as $type => $no)
                    @php
                        $isPassport = $type === 'passport';
                        $now = $isPassport ? $worker->passport_no : $worker->permit_no;
                    @endphp
                    <div class="card-form number-choice" wire:key="number-choice-{{ $type }}">
                        <flux:radio.group wire:model.live="numberChoices.{{ $type }}" :label="($isPassport ? 'Passport no. ' : 'Permit no. (PLKS) ').$now.' → '.$no">
                            <flux:radio value="new" :label="$isPassport ? 'New passport' : 'New permit'"
                                :description="$now.' is kept among the past '.($isPassport ? 'passports and becomes the old passport no.' : 'permits.')" />
                            <flux:radio value="correction" label="Correcting a mistake" :description="$now.' was typed wrong: it is replaced, and nothing is kept.'" />
                        </flux:radio.group>

                        @if (($numberChoices[$type] ?? null) === 'new')
                            <div class="form-grid">
                                @if ($isPassport)
                                    <flux:input wire:model="newDetails.passport.issue_place" label="Place of issue" />
                                    <flux:date-picker wire:model="newDetails.passport.expires_at" label="Passport expiry" :min="today()->addDay()->toDateString()" selectable-header />
                                    <flux:field>
                                        <flux:label badge="Optional">Reason for change</flux:label>
                                        @include('livewire.labour.partials.passport-reason', ['model' => 'newDetails.passport.reason'])
                                        <flux:error name="newDetails.passport.reason" />
                                    </flux:field>
                                @else
                                    <flux:date-picker wire:model="newDetails.permit.expires_at" label="Permit expiry"
                                        :max="\App\Models\Worker::latestPermitExpiry($worker->permit_expires_at)->toDateString()" selectable-header />
                                @endif
                            </div>
                        @endif
                    </div>
                @endforeach
            </flux:card>
        @endif

        <div class="settings-actions">
            <flux:button variant="filled" :href="$backUrl" wire:navigate>Cancel</flux:button>
            <flux:button type="submit" variant="primary" :disabled="! $files">
                Upload {{ count($files) ?: '' }} {{ Str::plural('document', count($files) ?: 2) }}
            </flux:button>
        </div>
    </form>
</div>
