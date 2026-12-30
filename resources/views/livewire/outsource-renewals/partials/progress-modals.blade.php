{{-- Outsource renewal page, after its approval: the form for each step (OutsourceRenewal::pendingSteps()), for the
     workers ticked, and closing. Each worker goes on alone: the ones not ticked wait at their step. --}}
@php
    $stepAt = fn (string $stage) => $progressStage === $stage ? collect($pending)->firstWhere('stage', $stage) : null;
@endphp

{{-- Approved: each worker still to submit goes to FWCMS/JIM (FOMEMA suitable), waits, or waits on hold --}}
<flux:modal name="outsource-fwcms" class="save-view-modal">
    @if ($step = $stepAt('approved'))
        @php
            $submitting = in_array('submit', $fwcmsChoices, true);
            $fwcmsWorkers = $step['workers']->concat($step['held'])->concat($step['waiting'])->unique('id');
        @endphp
        <form wire:submit="submitToFwcms" class="modal-form">
            <div class="mb-5">
                <flux:heading size="lg">Submit to FWCMS/JIM</flux:heading>
                <div class="card-header-text">
                    <flux:text inline>Submit each worker FOMEMA found suitable, or put them on hold.</flux:text>
                    <x-info about="submitting to FWCMS/JIM">
                        <p>A worker still waiting for FOMEMA waits: submit them once their result is in.</p>
                        <p>Put a worker on hold if Immigration hold them up (Special Pass, Senarai Syak) or their details need correcting. The others go on without them.</p>
                    </x-info>
                </div>
            </div>

            <div @class(['item-list progress-workers', 'progress-workers-grid' => $fwcmsWorkers->count() > 4])>
                @foreach ($fwcmsWorkers as $worker)
                    <div class="item-row" wire:key="fwcms-{{ $worker->id }}">
                        <div class="item-row-text">
                            <flux:text variant="strong">{{ $worker->name }}</flux:text>
                            <flux:text size="sm">{{ $worker->passport_no }} · FOMEMA {{ mb_strtolower($worker->fomemaLabel()) }}{{ $worker->isOnHold() && $worker->held_at ? ' · On hold since '.$worker->held_at->format('d M Y') : '' }}</flux:text>
                        </div>
                        <div class="item-row-value">
                            <flux:select wire:model.live="fwcmsChoices.{{ $worker->id }}" size="sm" aria-label="{{ $worker->name }}">
                                @if ($worker->isFomemaSuitable())
                                    <flux:select.option value="submit">Submit to FWCMS/JIM</flux:select.option>
                                @endif
                                <flux:select.option value="wait">{{ $worker->isFomemaSuitable() ? 'Not yet' : 'Wait for FOMEMA' }}</flux:select.option>
                                @foreach (\App\Models\OutsourceRenewal::HOLD_REASONS as $key => $label)
                                    <flux:select.option :value="$key">On hold · {{ $label }}</flux:select.option>
                                @endforeach
                            </flux:select>
                        </div>
                    </div>
                @endforeach
            </div>
            <flux:error name="fwcmsChoices" />

            <flux:date-picker wire:model="actionDate" :label="$submitting ? 'Submission date' : 'Date'" :max="today()->toDateString()" />
            @if ($submitting)
                <flux:input wire:model="actionNote" label="Comment" badge="Optional" />
            @endif

            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="filled">Cancel</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary">{{ $submitting ? 'Submit to FWCMS/JIM' : 'Save' }}</flux:button>
            </div>
        </form>
    @endif
</flux:modal>

{{-- Green card processed: the CIDB temporary pass (TP CIDB), from CIDB CIMS --}}
<flux:modal name="outsource-tp" class="save-view-modal">
    @if ($step = $stepAt('gc_processed'))
        <form wire:submit="recordTp" class="modal-form">
            <div>
                <flux:heading size="lg">CIDB temporary pass received</flux:heading>
                <div class="card-header-text">
                    <flux:text inline>Tick the workers whose TP came from CIDB CIMS.</flux:text>
                    <x-info about="the green card's expiry date">
                        <p>Different expiry dates? Record the workers of one date at a time.</p>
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

{{-- TP received: the ePass and the TP go to the contractor in e-CLAB, or stay with CLAB for a worker back with CLAB --}}
<flux:modal name="outsource-eclab" class="save-view-modal">
    @if ($step = $stepAt('tp_received'))
        @php $withClab = $step['workers']->filter->isWithClab(); @endphp
        <form wire:submit="complete" class="modal-form">
            <div>
                <flux:heading size="lg">ePass and TP uploaded to e-CLAB?</flux:heading>
                <div class="card-header-text">
                    <flux:text inline>Tick the workers done.</flux:text>
                    @if ($withClab->isNotEmpty())
                        <x-info about="workers back with CLAB">
                            <p>{{ $withClab->pluck('name')->join(', ', ' and ') }} {{ $withClab->count() === 1 ? 'is' : 'are' }} back with CLAB: no upload, CLAB keeps the ePass and the TP.</p>
                        </x-info>
                    @endif
                </div>
            </div>

            {{-- The runaway workers listed are those of the contractors of the workers ticked --}}
            @include('livewire.renewals.partials.progress-workers', ['stepWorkers' => $step['workers'], 'liveTicks' => true])
            @include('livewire.renewals.partials.runaway-answers')
            <flux:date-picker wire:model="actionDate" label="Date" :max="today()->toDateString()" />

            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="filled">Cancel</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary">Record</flux:button>
            </div>
        </form>
    @endif
</flux:modal>

{{-- Before any worker goes to FWCMS/JIM: close the renewal --}}
<flux:modal name="outsource-close" class="save-view-modal">
    @if ($renewal->canClose())
        <form wire:submit="closeRenewal" class="modal-form">
            <div>
                <flux:heading size="lg">Close renewal {{ $renewal->workorder_no }}?</flux:heading>
                <flux:text class="card-header-text">Nothing more happens to it, and its payment requests not paid are cancelled. Its workers can then be in another renewal.</flux:text>
            </div>

            <flux:textarea wire:model="actionReason" label="Reason" rows="2" />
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
