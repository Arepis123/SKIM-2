{{-- Batch page, after the CEO's approval: the stages recorded here (VdrBatch::NEXT_ACTIONS; FWCMS, Calling Visa and PLKS are on RecordStage), FWCMS rejection and closing --}}

{{-- Submitted: FWCMS rejected the batch --}}
<flux:modal name="batch-reject" class="save-view-modal">
    @if ($batch->status === 'submitted')
        <form wire:submit="rejectByFwcms" class="modal-form">
            <div>
                <flux:heading size="lg">Batch {{ $batch->batch_no }} rejected by FWCMS?</flux:heading>
                <flux:text class="card-header-text">The batch ends here. Its {{ $batch->workers->count() }} {{ str('worker')->plural($batch->workers->count()) }} keep their quota places.</flux:text>
            </div>

            <flux:textarea wire:model="actionReason" label="Reason given by FWCMS" rows="2" placeholder="e.g. The biodata did not match the agency's records." />
            <flux:date-picker wire:model="actionDate" label="Rejection date" :max="today()->toDateString()" :min="$batch->fwcms_submitted_at?->toDateString()" />

            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="ghost">Cancel</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="danger" icon="circle-x">Record rejection</flux:button>
            </div>
        </form>
    @endif
</flux:modal>

{{-- Calling Visa approved: who arrived, and who did not turn up (PTM) --}}
<flux:modal name="batch-arrival" class="picker-modal">
    @if ($batch->status === 'visa_approved')
        <form wire:submit="recordArrival" class="modal-form">
            <div>
                <flux:heading size="lg">Record arrival for batch {{ $batch->batch_no }}</flux:heading>
                <flux:text class="card-header-text">Tick the workers who did not turn up (PTM). Their places stay used; a replacement batch can apply for others.</flux:text>
            </div>

            <div class="modal-fields">
                <flux:date-picker wire:model="actionDate" label="Arrival date" :max="today()->toDateString()" :min="$batch->visa_approved_at?->toDateString()" />
            </div>

            <div class="worker-entries">
                @foreach ($batch->workers as $worker)
                    <div class="worker-entry" wire:key="ptm-{{ $worker->id }}">
                        <div class="worker-entry-name">
                            <flux:text variant="strong">{{ $worker->name }}</flux:text>
                            <flux:text size="sm">{{ $worker->passport_no }} · CV {{ $worker->cv_receipt_no ?? '—' }}</flux:text>
                        </div>
                        <flux:checkbox wire:model.live="ptmIds" :value="(string) $worker->id" label="Did not turn up (PTM)" />
                    </div>
                @endforeach
            </div>

            @if (count($ptmIds) === $batch->workers->count())
                <flux:callout color="amber" icon="user-x" heading="Nobody turned up" text="The batch will be closed. The workers keep their quota places." />
            @endif

            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="ghost">Cancel</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary" icon="plane-landing">
                    Record arrival: {{ $batch->workers->count() - count($ptmIds) }} of {{ $batch->workers->count() }} came
                </flux:button>
            </div>
        </form>
    @endif
</flux:modal>

{{-- Arrived, outsource: CLAB's contract (usually a year), before the handover (as in an outsource local transfer) --}}
<flux:modal name="batch-contract" class="save-view-modal">
    @if ($batch->canGenerateContract())
        @php $arrived = $batch->workers->where('is_ptm', false); @endphp
        <form wire:submit="generateContract" class="modal-form">
            <div>
                <flux:heading size="lg">Generate contract for batch {{ $batch->batch_no }}</flux:heading>
                <flux:text class="card-header-text">
                    CLAB places {{ $arrived->count() }} outsourced {{ str('worker')->plural($arrived->count()) }} with {{ $contractor->name }}, usually for a year. They must come back to CLAB when the contract ends.
                </flux:text>
            </div>

            <flux:date-picker wire:model.live="actionDate" label="Contract start" description="The planned handover date. The actual handover date sets the final dates."
                :min="$batch->arrived_at?->toDateString()" :max="today()->addDays(90)->toDateString()" />

            {{-- Usually 12 months; now and then shorter --}}
            <flux:select wire:model.live="contractMonths" label="Contract length">
                @foreach (range(\App\Support\OutsourceContract::MAX_MONTHS, 1) as $months)
                    <flux:select.option :value="$months">{{ $months }} {{ str('month')->plural($months) }}{{ $months === \App\Support\OutsourceContract::MONTHS ? ' (usual)' : '' }}</flux:select.option>
                @endforeach
            </flux:select>

            @if ($actionDate && (int) $contractMonths > 0)
                @php
                    $months = min((int) $contractMonths, \App\Support\OutsourceContract::MAX_MONTHS);
                    $startsOn = \Illuminate\Support\Carbon::parse($actionDate);
                    $endsOn = \App\Support\OutsourceContract::end($startsOn, $months);
                @endphp
                <flux:callout icon="calendar" color="sky" :heading="\App\Support\OutsourceContract::periodLabel($months).': '.$startsOn->format('d M Y').' to '.$endsOn->format('d M Y')"
                    :text="'The workers are due back with CLAB by '.$endsOn->format('d M Y').'.'" />
            @endif

            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="ghost">Cancel</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary" icon="file-text">Generate contract</flux:button>
            </div>
        </form>
    @endif
</flux:modal>

{{-- Arrived: hand the workers over; they become workers in Labour (outsource: on the contract) --}}
<flux:modal name="batch-handover" class="save-view-modal">
    @if ($batch->status === 'arrived')
        @php $arrived = $batch->workers->where('is_ptm', false); @endphp
        <form wire:submit="handOver" class="modal-form">
            <div>
                <flux:heading size="lg">Hand over {{ $arrived->count() }} {{ str('worker')->plural($arrived->count()) }} to {{ $contractor->name }}?</flux:heading>
                <flux:text class="card-header-text">
                    @if ($workorder->isOutsource())
                        Each one is added to Labour as an outsource worker placed with {{ $contractor->name }}, and their work permit (PLKS) is applied for. Print the Handover Letter for both sides to sign.
                    @else
                        Each one is added to Labour as a worker of {{ $contractor->name }}, and their work permit (PLKS) is applied for. Print the Handover Letter for both sides to sign.
                    @endif
                </flux:text>
            </div>

            <flux:date-picker wire:model.live="actionDate" label="Handover date" :max="today()->toDateString()" :min="$batch->arrived_at?->toDateString()" />

            @if ($batch->hasContract() && $actionDate)
                @php $handoverOn = \Illuminate\Support\Carbon::parse($actionDate); @endphp
                <flux:callout icon="file-text" color="sky" :heading="'Contract '.$batch->contract_no.': '.$handoverOn->format('d M Y').' to '.\App\Support\OutsourceContract::end($handoverOn, $batch->contractMonths())->format('d M Y')"
                    :text="'The '.$batch->contractPeriodLabel().' runs from the handover date. The workers are due back with CLAB when it ends.'" />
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

{{-- Before the workers arrive: close the batch --}}
<flux:modal name="batch-close" class="save-view-modal">
    @if ($batch->canClose())
        <form wire:submit="closeBatch" class="modal-form">
            <div>
                <flux:heading size="lg">Close batch {{ $batch->batch_no }}?</flux:heading>
                <flux:text class="card-header-text">Nothing more happens to it. Its {{ $batch->workers->count() }} {{ str('worker')->plural($batch->workers->count()) }} keep their quota places{{ $draft ? '; to give places back, take workers out of the draft instead' : '' }}.</flux:text>
            </div>

            <flux:textarea wire:model="actionReason" label="Reason" rows="2" placeholder="e.g. The contractor withdrew the application." />
            <flux:date-picker wire:model="actionDate" label="Closing date" :max="today()->toDateString()" :min="$batch->submitted_at->toDateString()" />

            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="ghost">Cancel</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="danger" icon="archive">Close batch</flux:button>
            </div>
        </form>
    @endif
</flux:modal>
