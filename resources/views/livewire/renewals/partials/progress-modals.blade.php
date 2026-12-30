{{-- Renewal page, after its approval: the form for each step (PermitRenewal::pendingSteps()), for the workers
     ticked, and closing. Each worker goes on alone: the ones not ticked wait at their step. --}}
@php
    $stepAt = fn (string $stage) => $progressStage === $stage ? collect($pending)->firstWhere('stage', $stage) : null;
@endphp

{{-- Approved: each worker still to submit goes to FWCMS/JIM (with their passport from the counter), or waits on hold while
     Immigration hold them up (PermitRenewal::HOLD_REASONS) --}}
<flux:modal name="renewal-jim-submit" class="save-view-modal">
    @if ($step = $stepAt('approved'))
        @php $submitting = in_array('submit', $jimChoices, true); @endphp
        <form wire:submit="submitToJim" class="modal-form">
            <div class="mb-5">
                <flux:heading size="lg">Submit to FWCMS/JIM</flux:heading>
                <div class="card-header-text">
                    <flux:text inline>Submit each worker, or put them on hold.</flux:text>
                    <x-info about="submitting to FWCMS/JIM">
                        <p>{{ $fromEclab ? 'The application goes' : 'The application and the passports go' }} to Immigration for each worker submitted.</p>
                        <p>Put a worker on hold if Immigration hold them up (Special Pass or Senarai Syak). The others go on without them.</p>
                        <p>A hold for a Special Pass is only noted: nothing is applied for or approved here. A Special Pass made in the contractor's Special Pass tab shows on the worker.</p>
                        <p>Submit the held worker once Immigration let them through.</p>
                    </x-info>
                </div>
            </div>

            {{-- More than 4 workers: two columns, in a wider modal --}}
            @php $jimWorkers = $step['held']->concat($step['workers']); @endphp
            <div @class(['item-list progress-workers', 'progress-workers-grid' => $jimWorkers->count() > 4])>
                @foreach ($jimWorkers as $worker)
                    <div class="item-row" wire:key="jim-{{ $worker->id }}">
                        <div class="item-row-text">
                            <flux:text variant="strong">{{ $worker->name }}</flux:text>
                            <flux:text size="sm">{{ $worker->passport_no }}{{ $worker->isOnHold() && $worker->held_at ? ' · On hold since '.$worker->held_at->format('d M Y') : '' }}</flux:text>
                            @if ($pass = $this->specialPasses->get($worker->id))
                                <flux:text size="sm">Special Pass {{ $pass->summary() }}</flux:text>
                            @endif
                        </div>
                        <div class="item-row-value">
                            <flux:select wire:model.live="jimChoices.{{ $worker->id }}" size="sm" aria-label="{{ $worker->name }}">
                                <flux:select.option value="submit">Submit to FWCMS/JIM</flux:select.option>
                                @foreach (\App\Models\PermitRenewal::HOLD_REASONS as $key => $label)
                                    <flux:select.option :value="$key">On hold · {{ $label }}</flux:select.option>
                                @endforeach
                            </flux:select>
                        </div>
                    </div>
                @endforeach
            </div>

            <flux:date-picker wire:model="actionDate" :label="$submitting ? 'Submission date' : 'Date put on hold'" :max="today()->toDateString()" />
            @if ($submitting)
                <flux:input wire:model="actionNote" label="Comment" badge="Optional" placeholder="e.g. a batch code" />
            @endif

            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="filled">Cancel</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary">{{ $submitting ? 'Submit to FWCMS/JIM' : 'Put on hold' }}</flux:button>
            </div>
        </form>
    @endif
</flux:modal>

{{-- Green card processed: the CIDB temporary pass (TP CIDB), from CIDB CIMS --}}
<flux:modal name="renewal-tp" class="save-view-modal">
    @if ($step = $stepAt('gc_processed'))
        <form wire:submit="recordTp" class="modal-form">
            <div>
                <flux:heading size="lg">CIDB temporary pass received</flux:heading>
                <div class="card-header-text">
                    <flux:text inline>Tick the workers whose TP came.</flux:text>
                    <x-info about="the CIDB temporary pass">
                        <p>The TP CIDB (Perakuan Pendaftaran Personel Binaan), from CIDB CIMS.</p>
                        <p>Different expiry dates? Record the workers of one date at a time.</p>
                        <p>Next, {{ $fromEclab ? 'upload the ePass and the TP to e-CLAB.' : 'notify the contractor that the ePass and the passports are ready.' }}</p>
                    </x-info>
                </div>
            </div>

            @include('livewire.renewals.partials.progress-workers', ['stepWorkers' => $step['workers']])
            <flux:date-picker wire:model="actionDate" label="Date received" :max="today()->toDateString()" />
            <flux:date-picker wire:model="cardValidUntil" label="Green card valid until" description:trailing="As on the TP. It goes on the workers' records." :min="today()->toDateString()" />

            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="filled">Cancel</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary">Record CIDB temporary pass</flux:button>
            </div>
        </form>
    @endif
</flux:modal>

{{-- From e-CLAB, CIDB temporary pass received: the ePass and the TP go to the e-CLAB portal, the end for those workers --}}
<flux:modal name="renewal-eclab-upload" class="save-view-modal">
    @if ($fromEclab && ($step = $stepAt('tp_received')))
        <form wire:submit="uploadToEclab" class="modal-form">
            <div>
                <flux:heading size="lg">ePass and TP uploaded to e-CLAB for {{ $renewal->eclab_no }}?</flux:heading>
                <div class="card-header-text">
                    <flux:text inline>Tick the workers uploaded.</flux:text>
                    <x-info about="uploading to e-CLAB">
                        <p>Each worker's ePass (work permit) and CIDB temporary pass go on the application in the e-CLAB portal, where the contractor gets them.</p>
                        <p>Upload each worker's as soon as it is ready. The others don't wait.</p>
                    </x-info>
                </div>
            </div>

            @include('livewire.renewals.partials.progress-workers', ['stepWorkers' => $step['workers']])
            @include('livewire.renewals.partials.runaway-answers')
            <flux:date-picker wire:model="actionDate" label="Upload date" :max="today()->toDateString()" />

            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="filled">Cancel</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary">Record upload</flux:button>
            </div>
        </form>
    @endif
</flux:modal>

{{-- At the counter, CIDB temporary pass received (or no permit): the contractor is told the ePass and the passports are ready,
     by SKIM's email, written and sent on its own page, which records it; or by phone or another email, recorded here --}}
<flux:modal name="renewal-tell" class="save-view-modal">
    @if (! $fromEclab && ($step = $stepAt('tp_received')))
        @php $bySkim = $toldVia === 'skim'; @endphp
        <form wire:submit="{{ $bySkim ? 'writeEmail' : 'tellContractor' }}" class="modal-form">
            <div>
                <flux:heading size="lg">Notify {{ $contractor->name }} that the ePass is ready</flux:heading>
                <div class="card-header-text">
                    <flux:text inline>{{ $bySkim ? 'Tick the workers to email them about.' : 'Tick the workers they were notified about.' }}</flux:text>
                    <x-info about="notifying the contractor">
                        <p>SKIM emails them the ePass (work permit) and the TP CIDB, and records it once sent.</p>
                        <p>If you called them, or emailed them outside SKIM, record it here.</p>
                        <p>The passports are collected at the counter or sent back by reverse courier.</p>
                        <p>A worker still with JIM is collected on another visit.</p>
                    </x-info>
                </div>
            </div>

            @include('livewire.renewals.partials.progress-workers', ['stepWorkers' => $step['workers']])
            <flux:radio.group wire:model.live="toldVia" label="How">
                @foreach (\App\Models\PermitRenewal::TOLD_VIA as $key => $label)
                    <flux:radio :value="$key" :label="$label" />
                @endforeach
            </flux:radio.group>
            @unless ($bySkim)
                @include('livewire.renewals.partials.runaway-answers')
                <flux:date-picker wire:model="actionDate" label="Date told" :max="today()->toDateString()" />
            @endunless

            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="filled">Cancel</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary">{{ $bySkim ? 'Write the email' : 'Contractor notified' }}</flux:button>
            </div>
        </form>
    @endif
</flux:modal>

{{-- At the counter, contractor told: the passports go back to them --}}
<flux:modal name="renewal-handover" class="save-view-modal">
    @if ($step = $stepAt('contractor_told'))
        <form wire:submit="handOver" class="modal-form">
            <div>
                <flux:heading size="lg">Hand the passports back to {{ $contractor->name }}?</flux:heading>
                <flux:text class="card-header-text">Tick the passports handed back. That is the end for those workers.</flux:text>
            </div>

            @include('livewire.renewals.partials.progress-workers', ['stepWorkers' => $step['workers']])
            <flux:radio.group wire:model.live="handoverType" label="Handover type">
                @foreach (\App\Models\PermitRenewal::HANDOVER_TYPES as $key => $label)
                    <flux:radio :value="$key" :label="$label" />
                @endforeach
            </flux:radio.group>
            <flux:date-picker wire:model="actionDate" label="Handover date" :max="today()->toDateString()" />
            @if ($handoverType === 'courier')
                <flux:input wire:model="actionNote" label="Courier tracking no." badge="Optional" />
            @endif

            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="filled">Cancel</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary">Hand over</flux:button>
            </div>
        </form>
    @endif
</flux:modal>

{{-- Before any worker goes to FWCMS/JIM: close the renewal --}}
<flux:modal name="renewal-close" class="save-view-modal">
    @if ($renewal->canClose())
        <form wire:submit="closeRenewal" class="modal-form">
            <div>
                <flux:heading size="lg">Close renewal {{ $renewal->workorder_no }}?</flux:heading>
                <flux:text class="card-header-text">Nothing more happens to it. Give the passports back to the contractor. Its workers can then be in another renewal.</flux:text>
            </div>

            <flux:textarea wire:model="actionReason" label="Reason" rows="2" placeholder="e.g. The contractor withdrew the application." />
            <flux:date-picker wire:model="actionDate" label="Closing date" :max="today()->toDateString()" :min="$renewal->submitted_at->toDateString()" />
            @include('livewire.renewals.partials.put-status-back')

            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="filled">Cancel</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="danger">Close renewal</flux:button>
            </div>
        </form>
    @endif
</flux:modal>
