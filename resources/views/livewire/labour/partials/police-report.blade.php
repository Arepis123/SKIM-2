{{-- Change Status: CLAB's police report for workers it can't trace. Kept once, and linked in the documents of each
     worker set to Runaway. --}}
<div class="flex flex-col gap-4">
    <div>
        <flux:heading>Police report</flux:heading>
        <flux:text class="card-header-text">Added to the documents of each worker set to Runaway.</flux:text>
    </div>

    <flux:file-upload wire:model="reportFile" accept=".pdf,.jpg,.jpeg,.png">
        <flux:file-upload.dropzone heading="Drop the police report or click to browse" text="PDF, JPG or PNG, up to 10 MB" inline with-progress />
    </flux:file-upload>

    @if ($reportFile)
        <flux:file-item :heading="$reportFile->getClientOriginalName()" :size="$reportFile->getSize()">
            <x-slot name="actions">
                <flux:file-item.remove wire:click="$set('reportFile', null)" />
            </x-slot>
        </flux:file-item>
    @endif
    <flux:error name="reportFile" />

    <div class="grid gap-4 sm:grid-cols-3">
        <flux:input wire:model="reportNo" label="Report no." placeholder="e.g. SENTUL/012345/26" />
        <flux:date-picker wire:model="reportDate" label="Report date" :max="today()->toDateString()" />
        <flux:input wire:model="reportStation" label="Police station" badge="Optional" placeholder="e.g. IPD Sentul" />
    </div>
</div>
