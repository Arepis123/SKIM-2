{{-- Renewal page, after the CEO's approval: the form for each step (PermitRenewal::pendingSteps()), for the workers
     ticked, and closing. Each worker goes on alone: the ones not ticked wait at their step. --}}
@php
    $stepAt = fn (string $stage) => $progressStage === $stage ? collect($pending)->firstWhere('stage', $stage) : null;
@endphp

{{-- Approved: each worker still to submit goes to JIM (with their passport from the counter), or waits on hold while
     Immigration hold them up (PermitRenewal::HOLD_REASONS) --}}
<flux:modal name="renewal-jim-submit" class="save-view-modal">
    @if ($step = $stepAt('approved'))
        @php $submitting = in_array('submit', $jimChoices, true); @endphp
        <form wire:submit="submitToJim" class="modal-form">
            <div class="mb-5">
                <flux:heading size="lg">Submit to JIM</flux:heading>
                <div class="card-header-text">
                    <flux:text inline>Submit each worker, or put them on hold.</flux:text>
                    <x-info about="submitting to JIM">
                        <p>{{ $fromEclab ? 'The application goes' : 'The application and the passports go' }} to Immigration for each worker submitted.</p>
                        <p>Put a worker on hold if Immigration hold them up (Special Pass or Senarai Syak). The others go on without them.</p>
                        <p>On hold for a Special Pass with none pending or in force: one is applied for, saved in the contractor's Special Pass tab and sent to the CEO.</p>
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
                                <flux:select.option value="submit">Submit to JIM</flux:select.option>
                                @foreach (\App\Models\PermitRenewal::HOLD_REASONS as $key => $label)
                                    <flux:select.option :value="$key">On hold · {{ $label }}</flux:select.option>
                                @endforeach
                            </flux:select>
                        </div>
                    </div>
                @endforeach
            </div>

            {{-- On hold for a Special Pass with none pending or in force: one application for them, sent to the CEO --}}
            @if (($applicants = $this->jimSpecialPassApplicants)->isNotEmpty())
                <flux:field>
                    <flux:label>Special Pass reason</flux:label>
                    <flux:autocomplete wire:model="specialPassReason" placeholder="Choose or type a reason">
                        @foreach (\App\Support\OptionLists::values('special-pass-reasons') as $option)
                            <flux:autocomplete.item>{{ $option }}</flux:autocomplete.item>
                        @endforeach
                    </flux:autocomplete>
                    <flux:description>{{ $applicants->count() <= 3 ? $applicants->pluck('name')->join(', ', ' and ').' '.($applicants->count() === 1 ? 'has' : 'have') : $applicants->count().' workers have' }} no Special Pass. One is applied for and sent to the CEO.</flux:description>
                    <flux:error name="specialPassReason" />
                </flux:field>
            @endif

            <flux:date-picker wire:model="actionDate" :label="$submitting ? 'Submission date' : 'Date put on hold'" :max="today()->toDateString()" />
            @if ($submitting)
                <flux:input wire:model="actionNote" label="Comment" badge="Optional" placeholder="e.g. a batch code" />
            @endif

            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="ghost">Cancel</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary" :icon="$submitting ? 'send' : 'clock'">{{ $submitting ? 'Submit to JIM' : 'Put on hold' }}</flux:button>
            </div>
        </form>
    @endif
</flux:modal>

{{-- Renewed by JIM: the CIDB temporary pass (TP CIDB), from CIDB CIMS once the green card renewal is paid --}}
<flux:modal name="renewal-tp" class="save-view-modal">
    @if ($step = $stepAt('jim_received'))
        <form wire:submit="recordTp" class="modal-form">
            <div>
                <flux:heading size="lg">CIDB temporary pass received</flux:heading>
                <div class="card-header-text">
                    <flux:text inline>Tick the workers whose TP came.</flux:text>
                    <x-info about="the CIDB temporary pass">
                        <p>The TP CIDB (Perakuan Pendaftaran Personel Binaan), from CIDB CIMS.</p>
                        <p>Next, {{ $fromEclab ? 'upload the ePass and the TP to e-CLAB.' : 'tell the contractor the ePass and the passports are ready.' }}</p>
                    </x-info>
                </div>
            </div>

            @include('livewire.renewals.partials.progress-workers', ['stepWorkers' => $step['workers']])
            <flux:date-picker wire:model="actionDate" label="Date received" :max="today()->toDateString()" />

            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="ghost">Cancel</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary" icon="inbox">Record CIDB temporary pass</flux:button>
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
            <flux:date-picker wire:model="actionDate" label="Upload date" :max="today()->toDateString()" />

            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="ghost">Cancel</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary" icon="upload">Record upload</flux:button>
            </div>
        </form>
    @endif
</flux:modal>

{{-- At the counter, CIDB temporary pass received (or no permit): the contractor is told the ePass and the passports are ready --}}
<flux:modal name="renewal-tell" class="save-view-modal">
    @if (! $fromEclab && ($step = $stepAt('tp_received')))
        <form wire:submit="tellContractor" class="modal-form">
            <div>
                <flux:heading size="lg">Tell {{ $contractor->name }} the ePass is ready</flux:heading>
                <div class="card-header-text">
                    <flux:text inline>Tick the workers they were told about.</flux:text>
                    <x-info about="telling the contractor">
                        <p>Email them the ePass (work permit) to download, or call them.</p>
                        <p>The passports are collected at the counter or sent back by reverse courier.</p>
                        <p>A worker still with JIM is collected on another visit.</p>
                    </x-info>
                </div>
            </div>

            @include('livewire.renewals.partials.progress-workers', ['stepWorkers' => $step['workers']])
            <flux:radio.group wire:model="toldVia" label="How">
                @foreach (\App\Models\PermitRenewal::TOLD_VIA as $key => $label)
                    <flux:radio :value="$key" :label="$label" />
                @endforeach
            </flux:radio.group>
            <flux:date-picker wire:model="actionDate" label="Date told" :max="today()->toDateString()" />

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
                    <flux:button variant="ghost">Cancel</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary" icon="handshake">Hand over</flux:button>
            </div>
        </form>
    @endif
</flux:modal>

{{-- Before any worker goes to JIM: close the renewal --}}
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
