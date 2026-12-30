{{-- Renewal > Green Card > details: whose green card is replaced and why, how far it is, and its payment requests; its next step is the button on top --}}
<div class="list-page">
    @php $transferredOn = $replacement->greenCardTransferredOn(); @endphp

    <x-breadcrumbs :items="[
        ['label' => 'Renewal'],
        ['label' => 'Green Card', 'href' => route('green-cards.index')],
        ['label' => 'Replacement Details'],
    ]" />

    <div class="list-header">
        <div>
            <flux:heading size="xl" level="1">Green Card Replacement Details</flux:heading>
            <div class="identity-line">
                <flux:text variant="strong">{{ $replacement->workorder_no }}</flux:text>
                <flux:text class="identity-sep" aria-hidden="true">·</flux:text>
                <flux:text variant="strong">{{ $replacement->name }}</flux:text>
                <flux:badge size="sm">{{ $replacement->reasonLabel() }}</flux:badge>
                <flux:badge size="sm" :color="$replacement->stageColor()">{{ $replacement->stageLabel() }}</flux:badge>
            </div>
        </div>

        <div class="detail-actions">
            @if ($canCancel)
                <flux:button wire:click="startCancel">Cancel replacement</flux:button>
            @endif
            @if ($canAsk)
                <flux:button variant="primary" :href="$replacement->paymentPage()" wire:navigate>Request green card payment</flux:button>
            @elseif ($nextStep === 'gc_transferred')
                <flux:button variant="primary" wire:click="startStep">Processed GC/TP</flux:button>
            @elseif ($nextStep === 'gc_processed')
                <flux:button variant="primary" wire:click="startStep">Record CIDB temporary pass</flux:button>
            @endif
        </div>
    </div>

    <div class="application-form">
        <flux:card size="sm">
            <flux:heading>Replacement</flux:heading>
            <div>
                <div>
                    <flux:text>Worker</flux:text>
                    <flux:heading>
                        @if ($replacement->worker_id && auth()->user()->canOpen('labour'))
                            <flux:link :href="route('labour.workers.show', $replacement->worker_id)" variant="ghost" wire:navigate>{{ $replacement->name }}</flux:link>
                        @else
                            {{ $replacement->name }}
                        @endif
                    </flux:heading>
                </div>
                <div>
                    <flux:text>Passport no.</flux:text>
                    <flux:heading>{{ $replacement->passport_no ?: '—' }}</flux:heading>
                </div>
                <div>
                    <flux:text>Nationality</flux:text>
                    <flux:heading>{{ $replacement->nationality ?? '—' }}</flux:heading>
                </div>
                <div>
                    <flux:text>Contractor</flux:text>
                    <flux:heading>{{ $replacement->contractorName() }}</flux:heading>
                </div>
                <div>
                    <flux:text>Contractor's payment ref. no.</flux:text>
                    <flux:heading>{{ $replacement->contractor_payment_ref ?? '—' }}</flux:heading>
                </div>
                @if ($replacement->note)
                    <div>
                        <flux:text>Note</flux:text>
                        <flux:heading>{{ $replacement->note }}</flux:heading>
                    </div>
                @endif
            </div>
        </flux:card>

        <flux:card size="sm">
            <flux:heading>Progress</flux:heading>
            <flux:timeline align="start" class="activity-full">
                @foreach ($progress as $step)
                    <flux:timeline.item wire:key="step-{{ $loop->index }}">
                        <flux:timeline.indicator :color="match (true) { $step['title'] === 'Cancelled' => 'red', $step['date'] !== null => 'green', default => null }">
                            <flux:icon :name="match (true) { $step['title'] === 'Cancelled' => 'circle-x', $step['date'] !== null => 'circle-check', default => 'clock' }" variant="micro" />
                        </flux:timeline.indicator>
                        <flux:timeline.content>
                            <div class="activity-row">
                                <flux:text :variant="$step['date'] ? 'strong' : null">{{ $step['title'] }}</flux:text>
                                <flux:text>{{ $step['date']?->format('d M Y') ?? 'Not yet' }}</flux:text>
                            </div>
                            @if ($step['detail'])
                                <flux:text size="sm">{{ $step['detail'] }}</flux:text>
                            @endif
                        </flux:timeline.content>
                    </flux:timeline.item>
                @endforeach
            </flux:timeline>
        </flux:card>

        @include('livewire.payment-requests.partials.renewal-list', ['renewal' => $replacement, 'requestFor' => null,
            'none' => $replacement->stage === 'cancelled' ? 'It was cancelled before one was made.' : 'Request the money to pay CIDB with.'])
    </div>

    {{-- The money is transferred and CIDB paid in CIMS --}}
    <flux:modal name="replacement-process" class="save-view-modal">
        @if ($nextStep === 'gc_transferred')
            <form wire:submit="process" class="modal-form">
                <div>
                    <flux:heading size="lg">Processed GC/TP</flux:heading>
                    <flux:text class="card-header-text">CIDB is paid in CIMS. The invoice no. can wait: add it to the payment request, with the receipt.</flux:text>
                </div>

                <flux:input wire:model="proformaInvoice" label="Proforma invoice no." badge="Optional" placeholder="e.g. PFHQP26120001234" />
                <flux:date-picker wire:model="actionDate" label="Date processed" :min="$transferredOn->toDateString()" :max="today()->toDateString()" />

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="filled">Cancel</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="primary">Record</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>

    {{-- The CIDB temporary pass is in: the end --}}
    <flux:modal name="replacement-tp" class="save-view-modal">
        @if ($nextStep === 'gc_processed')
            <form wire:submit="recordTp" class="modal-form">
                <div>
                    <flux:heading size="lg">CIDB temporary pass received</flux:heading>
                    <flux:text class="card-header-text">The TP CIDB, from CIDB CIMS. It completes the replacement.</flux:text>
                </div>

                <flux:date-picker wire:model="actionDate" label="Date received" :min="$replacement->gc_processed_at->toDateString()" :max="today()->toDateString()" />
                <flux:date-picker wire:model="cardValidUntil" label="Green card valid until" description:trailing="As on the TP. It goes on the worker's record." :min="today()->toDateString()" />

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="filled">Cancel</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="primary">Record CIDB temporary pass</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>

    <flux:modal name="replacement-cancel" class="save-view-modal">
        @if ($canCancel)
            <form wire:submit="cancel" class="modal-form">
                <div>
                    <flux:heading size="lg">Cancel {{ $replacement->workorder_no }}?</flux:heading>
                    <flux:text class="card-header-text">The worker can have another one opened.</flux:text>
                </div>

                <flux:textarea wire:model="cancelReason" label="Reason" rows="2" />

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="filled">Keep it</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="danger">Cancel replacement</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
</div>
