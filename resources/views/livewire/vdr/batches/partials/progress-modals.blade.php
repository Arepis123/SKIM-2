{{-- Batch page, once it is approved: the steps recorded here for the workers ticked (VdrBatch::pendingSteps(); FWCMS, Calling Visa and PLKS are on RecordStage), FWCMS rejection and closing.
     A step's window still open once someone else has recorded its last workers says so (step-recorded) --}}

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
                    <flux:button variant="filled">Cancel</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="danger">Record rejection</flux:button>
            </div>
        </form>
    @endif
</flux:modal>

{{-- From FWCMS until the batch ends: the workers whose eVisas were submitted, or printed --}}
<flux:modal name="batch-evisa" class="picker-modal">
    @if ($evisaOpen)
        @php $evisaWorkers = $batch->evisaWaiting($evisaStep === 'printed' ? 'printed' : 'submitted'); @endphp
        <form wire:submit="recordEvisa" class="modal-form">
            <div>
                <flux:heading size="lg">Record eVisa for batch {{ $batch->batch_no }}</flux:heading>
                <flux:text class="card-header-text">Tick the workers whose eVisa was {{ $evisaStep }} on this date. The others can be recorded later.</flux:text>
            </div>

            <div class="modal-fields">
                <flux:radio.group wire:model.live="evisaStep" label="What happened" variant="segmented">
                    <flux:radio value="submitted" :label="'Submitted ('.$batch->evisaWaiting('submitted')->count().' waiting)'" :disabled="$batch->evisaWaiting('submitted')->isEmpty()" />
                    <flux:radio value="printed" :label="'Printed ('.$batch->evisaWaiting('printed')->count().' waiting)'" :disabled="$batch->evisaWaiting('printed')->isEmpty()" />
                </flux:radio.group>

                <flux:date-picker wire:model="actionDate" :label="$evisaStep === 'printed' ? 'Printed on' : 'Submitted on'" :max="today()->toDateString()" :min="$batch->fwcms_submitted_at?->toDateString()" />
            </div>

            <flux:checkbox.group wire:model.live="evisaIds" wire:key="evisa-{{ $evisaStep }}">
                @if ($evisaWorkers->count() > 1)
                    <flux:checkbox.all :label="'All '.$evisaWorkers->count().' workers'" />
                @endif
                <div class="worker-entries mt-3">
                    @foreach ($evisaWorkers as $worker)
                        <flux:checkbox :value="(string) $worker->id" :label="$worker->name" wire:key="evisa-{{ $evisaStep }}-{{ $worker->id }}"
                            :description="$worker->passport_no.($evisaStep === 'printed' ? ' · submitted '.$worker->evisa_submitted_at->format('d M Y') : '')" />
                    @endforeach
                </div>
            </flux:checkbox.group>
            <flux:error name="evisaIds" />

            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="filled">Cancel</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary" :disabled="! $evisaIds">Record {{ $evisaIds ? count($evisaIds).' ' : '' }}as {{ $evisaStep }}</flux:button>
            </div>
        </form>
    @elseif ($actionDate !== '')
        @include('livewire.vdr.batches.partials.step-recorded')
    @endif
</flux:modal>

{{-- Once some have a visa: who arrived on a date, or did not turn up (PTM). The others are still to arrive --}}
<flux:modal name="batch-arrival" class="picker-modal">
    @if (isset($steps['arrival']) || $batch->canRecordPtm())
        @php
            $marksPtm = $arrivalOutcome === 'ptm';
            $canArrive = $batch->arrivalWaiting();
            $awaited = $batch->canRecordPtm() ? $batch->toArrive() : $canArrive;
            $arrivalWorkers = $marksPtm ? $awaited : $canArrive;
            $noVisa = $awaited->count() - $canArrive->count();
        @endphp
        <form wire:submit="recordArrival" class="modal-form">
            <div>
                <flux:heading size="lg">Record arrival for batch {{ $batch->batch_no }}</flux:heading>
                <flux:text class="card-header-text">
                    @if ($marksPtm)
                        Tick the workers who will not come. Their places stay used; a replacement batch can apply for others.
                    @else
                        Tick the workers who arrived on this date. The others are still to arrive: record them on the day they come.
                    @endif
                </flux:text>
            </div>

            <div class="modal-fields">
                <flux:radio.group wire:model.live="arrivalOutcome" label="What happened" variant="segmented">
                    <flux:radio value="arrived" label="Arrived" :disabled="$canArrive->isEmpty()" />
                    <flux:radio value="ptm" label="Did not turn up (PTM)" :disabled="! $batch->canRecordPtm()" />
                </flux:radio.group>

                <flux:date-picker wire:model="actionDate" :label="$marksPtm ? 'As of' : 'Arrival date'" :max="today()->toDateString()" :min="$batch->visa_approved_at?->toDateString()" />
            </div>

            <flux:checkbox.group wire:model.live="progressIds" wire:key="arrival-{{ $arrivalOutcome }}">
                @if ($arrivalWorkers->count() > 1)
                    <flux:checkbox.all :label="'All '.$arrivalWorkers->count().' workers'" />
                @endif
                <div class="worker-entries mt-3">
                    @foreach ($arrivalWorkers as $worker)
                        <flux:checkbox :value="(string) $worker->id" :label="$worker->name" wire:key="arrival-{{ $arrivalOutcome }}-{{ $worker->id }}"
                            :description="$worker->passport_no.' · '.($worker->visaPrintedAt() ? $worker->visaLabel() : 'no visa yet')" />
                    @endforeach
                </div>
            </flux:checkbox.group>
            <flux:error name="progressIds" />

            @if ($marksPtm && count($progressIds) === $batch->workers->where('is_ptm', false)->count())
                <flux:callout color="amber" icon="user-x" heading="Nobody turned up" text="The batch will be closed. The workers keep their quota places." />
            @elseif (! $marksPtm && $noVisa)
                <flux:text size="sm">{{ $noVisa }} more {{ $noVisa === 1 ? 'has' : 'have' }} no visa recorded yet. If they came, record their visa first.</flux:text>
            @endif

            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="filled">Cancel</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary" :disabled="! $progressIds">Record {{ $progressIds ? count($progressIds).' ' : '' }}as {{ $marksPtm ? 'PTM' : 'arrived' }}</flux:button>
            </div>
        </form>
    @elseif ($actionDate !== '')
        @include('livewire.vdr.batches.partials.step-recorded')
    @endif
</flux:modal>

{{-- Arrived, outsource: CLAB's contract (usually a year), before the handover (as in an outsource local transfer) --}}
<flux:modal name="batch-contract" class="save-view-modal">
    @if (isset($steps['contract']))
        <form wire:submit="generateContract" class="modal-form">
            <div>
                <flux:heading size="lg">Generate contract for batch {{ $batch->batch_no }}</flux:heading>
                <flux:text class="card-header-text">
                    CLAB places the outsourced workers ticked with {{ $contractor->name }}, usually for a year. They must come back to CLAB when the contract ends.
                </flux:text>
            </div>

            @include('livewire.vdr.batches.partials.progress-workers', ['stepWorkers' => $steps['contract']['workers']])

            <flux:date-picker wire:model.live="actionDate" label="Contract start" description="The planned handover date. The actual handover date sets the final dates."
                :min="$steps['contract']['workers']->min('entry_date')?->toDateString()" :max="today()->addDays(90)->toDateString()" />

            {{-- Usually 12 months; now and then shorter --}}
            <flux:select wire:model.live="contractMonths" label="Contract length">
                @foreach (range(\App\Support\OutsourceContract::MAX_MONTHS, 1) as $months)
                    <flux:select.option :value="$months">{{ $months }} {{ str('month')->plural($months) }}</flux:select.option>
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
                    <flux:button variant="filled">Cancel</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary">Generate contract</flux:button>
            </div>
        </form>
    @elseif ($actionDate !== '')
        @include('livewire.vdr.batches.partials.step-recorded')
    @endif
</flux:modal>

{{-- Arrived: hand the workers over; they become workers in Labour (outsource: on the contract) --}}
<flux:modal name="batch-handover" class="save-view-modal">
    @if (isset($steps['handover']))
        @php $ready = $steps['handover']['workers']; @endphp
        <form wire:submit="handOver" class="modal-form">
            <div>
                <flux:heading size="lg">Hand workers over to {{ $contractor->name }}?</flux:heading>
                <flux:text class="card-header-text">
                    @if ($workorder->isOutsource())
                        Each one is added to Labour as an outsource worker placed with {{ $contractor->name }}, and their work permit (PLKS) is applied for. Print the Handover Letter for both sides to sign.
                    @else
                        Each one is added to Labour as a worker of {{ $contractor->name }}, and their work permit (PLKS) is applied for. Print the Handover Letter for both sides to sign.
                    @endif
                </flux:text>
            </div>

            @include('livewire.vdr.batches.partials.progress-workers', ['stepWorkers' => $ready])

            <flux:date-picker wire:model.live="actionDate" label="Handover date" :max="today()->toDateString()" :min="$ready->min('entry_date')?->toDateString()" />

            @if ($workorder->isOutsource() && $actionDate)
                @php
                    $handoverOn = \Illuminate\Support\Carbon::parse($actionDate);
                    $byLength = $ready->groupBy('contract_months')->sortKeys();
                    $until = fn ($months) => \App\Support\OutsourceContract::end($handoverOn, (int) $months)->format('d M Y');
                @endphp
                @if ($byLength->count() === 1)
                    <flux:callout icon="file-text" color="sky" :heading="'Contract: '.$handoverOn->format('d M Y').' to '.$until($byLength->keys()->first())"
                        text="It runs from the handover date. The workers are due back with CLAB when it ends." />
                @else
                    {{-- Their contracts were made for different lengths: whose ends when --}}
                    <flux:callout icon="file-text" color="sky" :heading="'Contracts from '.$handoverOn->format('d M Y')">
                        <flux:callout.text>
                            @foreach ($byLength as $months => $some)
                                <p>{{ \App\Support\OutsourceContract::periodLabel((int) $months) }}, to {{ $until($months) }}: {{ $named($some) }}</p>
                            @endforeach
                            <p>The workers are due back with CLAB when theirs ends.</p>
                        </flux:callout.text>
                    </flux:callout>
                @endif
            @endif

            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="filled">Cancel</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary">Hand over</flux:button>
            </div>
        </form>
    @elseif ($actionDate !== '')
        @include('livewire.vdr.batches.partials.step-recorded')
    @endif
</flux:modal>

{{-- Handed over: a worker left before their work permit (PLKS) was issued, from their row --}}
<flux:modal name="batch-no-plks" class="save-view-modal">
    @if ($gone = $batch->plksWaiting()->firstWhere('id', $noPlksId))
        <form wire:submit="recordNoPlks" class="modal-form">
            <div>
                <flux:heading size="lg">No PLKS will come for {{ $gone->name }}?</flux:heading>
                <flux:text class="card-header-text">For a worker who left after the handover, before their work permit was issued. The batch no longer waits for it, and their place stays used.</flux:text>
            </div>

            <flux:textarea wire:model="actionReason" label="Reason" rows="2" placeholder="e.g. Went home before the PLKS was issued." />
            <flux:date-picker wire:model="actionDate" label="As of" :max="today()->toDateString()" :min="$gone->handed_over_at->toDateString()" />

            @if ($batch->workers->filter(fn ($worker) => $worker->stage() !== null)->count() === 1)
                <flux:callout color="amber" icon="circle-check" heading="The batch will be complete" text="No other worker is waited for, so it ends here and is marked as done. Only a Super Admin can undo that." />
            @endif
            @if ($gone->labourWorker?->status === 'active')
                <flux:text size="sm">In Labour they are still Active, and this does not change that. If they have left, change it in Labour > Change Status.</flux:text>
            @endif

            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="filled">Cancel</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary">Record no PLKS</flux:button>
            </div>
        </form>
    @elseif ($noPlksId)
        @include('livewire.vdr.batches.partials.step-recorded', ['one' => true])
    @endif
</flux:modal>

{{-- Before the first worker arrives: close the batch --}}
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
                    <flux:button variant="filled">Cancel</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="danger">Close batch</flux:button>
            </div>
        </form>
    @endif
</flux:modal>
