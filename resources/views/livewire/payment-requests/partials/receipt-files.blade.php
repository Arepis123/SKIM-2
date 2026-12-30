{{-- Choosing the CIDB receipts of a green card payment request (TakesReceiptFiles): the files to upload, a row each --}}
<div>
    <flux:file-upload wire:model="incoming" multiple :accept="'.'.implode(',.', \App\Models\PaymentRequestFile::TYPES)">
        <flux:file-upload.dropzone heading="Drop files or click to browse" text="PDF or images, up to 10 MB each and {{ $this::MAX_FILES }} files at a time" inline with-progress />
    </flux:file-upload>
    <flux:error name="incoming" />
    <flux:error name="incoming.*" />
    <flux:error name="files" />
    <flux:error name="files.*" />

    @if ($files)
        <div class="item-list upload-list">
            @foreach ($files as $i => $file)
                @php $name = $file->getClientOriginalName(); @endphp
                <div class="item-row" wire:key="receipt-{{ $i }}-{{ $file->getFilename() }}">
                    <div class="item-row-text">
                        <div class="truncate" title="{{ $name }}"><flux:text variant="strong">{{ $name }}</flux:text></div>
                        <flux:text size="sm">{{ \Illuminate\Support\Number::fileSize($file->getSize()) }}</flux:text>
                    </div>
                    <flux:button variant="ghost" size="sm" icon="x" inset="top bottom" wire:click="dropFile({{ $i }})" aria-label="Remove {{ $name }}" />
                </div>
            @endforeach
        </div>
    @endif
</div>
