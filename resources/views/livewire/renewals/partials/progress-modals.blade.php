{{-- Renewal page, after the CEO's approval: the form for each stage (PermitRenewal::nextAction()), and closing --}}

{{-- Approved: taken to JIM, with the passports when it was made at the counter --}}
<flux:modal name="renewal-jim-submit" class="save-view-modal">
    @if ($renewal->status === 'approved')
        <form wire:submit="submitToJim" class="modal-form">
            <div>
                <flux:heading size="lg">Submit renewal {{ $renewal->workorder_no }} to JIM</flux:heading>
                <flux:text class="card-header-text">{{ $renewal->isFromEclab() ? 'The application goes' : 'The application and '.$workers->count().' '.str('passport')->plural($workers->count()).' go' }} to Immigration. If JIM issue a special pass meanwhile, note it in the tracking log.</flux:text>
            </div>

            <flux:date-picker wire:model="actionDate" label="Submission date" :max="today()->toDateString()" />
            <flux:input wire:model="actionNote" label="Comment" badge="Optional" placeholder="e.g. a batch code" />

            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="ghost">Cancel</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary" icon="send">Submit to JIM</flux:button>
            </div>
        </form>
    @endif
</flux:modal>

{{-- Received from JIM: the CIDB temporary pass (TP CIDB), from CIDB CIMS once the green card renewal is paid --}}
<flux:modal name="renewal-tp" class="save-view-modal">
    @if ($renewal->status === 'jim_received')
        <form wire:submit="recordTp" class="modal-form">
            <div>
                <flux:heading size="lg">CIDB temporary pass received for renewal {{ $renewal->workorder_no }}</flux:heading>
                <flux:text class="card-header-text">The TP CIDB (Perakuan Pendaftaran Personel Binaan) from CIDB CIMS. Next, {{ $renewal->isFromEclab() ? 'upload the ePass and the TP to e-CLAB.' : 'tell the contractor the ePass and the passports are ready.' }}</flux:text>
            </div>

            <flux:date-picker wire:model="actionDate" label="Date received" :max="today()->toDateString()" :min="$renewal->jim_received_at?->toDateString()" />

            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="ghost">Cancel</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary" icon="inbox">Record CIDB temporary pass</flux:button>
            </div>
        </form>
    @endif
</flux:modal>

{{-- From e-CLAB, CIDB temporary pass received: the ePass and the TP go to the e-CLAB portal, which completes it --}}
<flux:modal name="renewal-eclab-upload" class="save-view-modal">
    @if ($renewal->status === 'tp_received' && $renewal->isFromEclab())
        <form wire:submit="uploadToEclab" class="modal-form">
            <div>
                <flux:heading size="lg">ePass and TP uploaded to e-CLAB for {{ $renewal->eclab_no }}?</flux:heading>
                <flux:text class="card-header-text">Upload the ePass (work permit) and the CIDB temporary pass to the application in the e-CLAB portal, where the contractor gets them. The renewal is then complete.</flux:text>
            </div>

            <flux:date-picker wire:model="actionDate" label="Upload date" :max="today()->toDateString()" :min="$renewal->tp_received_at?->toDateString()" />

            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="ghost">Cancel</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary" icon="upload">Record upload</flux:button>
            </div>
        </form>
    @endif
</flux:modal>

{{-- At the counter, CIDB temporary pass received: the contractor is told the ePass and the passports are ready --}}
<flux:modal name="renewal-tell" class="save-view-modal">
    @if ($renewal->status === 'tp_received' && ! $renewal->isFromEclab())
        <form wire:submit="tellContractor" class="modal-form">
            <div>
                <flux:heading size="lg">Tell {{ $contractor->name }} the ePass is ready</flux:heading>
                <flux:text class="card-header-text">Email them the ePass (work permit) to download, or call them. Tell them the passports are ready to collect at the counter, or to be sent by reverse courier.</flux:text>
            </div>

            <flux:radio.group wire:model="toldVia" label="How">
                @foreach (\App\Models\PermitRenewal::TOLD_VIA as $key => $label)
                    <flux:radio :value="$key" :label="$label" />
                @endforeach
            </flux:radio.group>
            <flux:date-picker wire:model="actionDate" label="Date told" :max="today()->toDateString()" :min="$renewal->tp_received_at?->toDateString()" />

            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="ghost">Cancel</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary" icon="mail">Contractor told</flux:button>
            </div>
        </form>
    @endif
</flux:modal>

{{-- At the counter, contractor told: the passports go back to them --}}
<flux:modal name="renewal-handover" class="save-view-modal">
    @if ($renewal->status === 'contractor_told')
        <form wire:submit="handOver" class="modal-form">
            <div>
                <flux:heading size="lg">Hand the passports back to {{ $contractor->name }}?</flux:heading>
                <flux:text class="card-header-text">The renewal is then complete.</flux:text>
            </div>

            <flux:radio.group wire:model.live="handoverType" label="Handover type">
                @foreach (\App\Models\PermitRenewal::HANDOVER_TYPES as $key => $label)
                    <flux:radio :value="$key" :label="$label" />
                @endforeach
            </flux:radio.group>
            <flux:date-picker wire:model="actionDate" label="Handover date" :max="today()->toDateString()" :min="$renewal->contractor_told_at?->toDateString()" />
            @if ($handoverType === 'courier')
                <flux:input wire:model="actionNote" label="Courier tracking no." badge="Optional" />
            @endif

            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="ghost">Cancel</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary" icon="handshake">Hand over</flux:button>
            </div>
        </form>
    @endif
</flux:modal>

{{-- Before it goes to JIM: close the renewal --}}
<flux:modal name="renewal-close" class="save-view-modal">
    @if ($renewal->canClose())
        <form wire:submit="closeRenewal" class="modal-form">
            <div>
                <flux:heading size="lg">Close renewal {{ $renewal->workorder_no }}?</flux:heading>
                <flux:text class="card-header-text">Nothing more happens to it. Give the passports back to the contractor. Its workers can then be in another renewal.</flux:text>
            </div>

            <flux:textarea wire:model="actionReason" label="Reason" rows="2" placeholder="e.g. The contractor withdrew the application." />
            <flux:date-picker wire:model="actionDate" label="Closing date" :max="today()->toDateString()" :min="$renewal->submitted_at->toDateString()" />

            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="ghost">Cancel</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="danger" icon="archive">Close renewal</flux:button>
            </div>
        </form>
    @endif
</flux:modal>
