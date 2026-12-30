{{-- Renewal > Payment Requests > New: PLKS, outsource or green cards replaced, and what for, then the workers to tick (of the
     renewals; for a PLKS FOMEMA request, the Normal workers of each contractor added, with its e-CLAB payment; green cards,
     application by application), then the requests SKIM will make. VDR > Payment Requests > New: what for, then its batches --}}
<div class="list-page">
    @php
        $vdr = $this->isForVdr();
        $kinds = \App\Models\PaymentRequest::kindsIn($module);
        $payments = \App\Models\PaymentRequest::purposesFor($kind);
        $plksFomema = $this->isPlksFomema();
        $greenCards = $this->isForGreenCards();
        $replacements = $this->isForReplacements();
        $varies = $this->amountsVary();
        $setAmount = \App\Models\PaymentRequest::setAmount($purpose, $kind);
        $requestFee = \App\Models\PaymentRequest::requestFee($purpose);
        $tickedIds = $this->picked();
        $plan = $this->plan;
        $renewal = $this->renewal;
        $contractors = $plksFomema ? $this->contractors : collect();
        $rm = fn ($amount) => 'RM '.number_format((float) $amount, 2);
    @endphp

    <x-breadcrumbs :items="[
        ['label' => \App\Models\User::MODULES[$module]],
        ['label' => 'Payment Requests', 'href' => \App\Models\PaymentRequest::pageIn($module, 'index')],
        ['label' => 'New Payment Request'],
    ]" />

    <div>
        <flux:heading size="xl" level="1">New Payment Request</flux:heading>
        <flux:subheading>What CLAB is to pay for the workers ticked. It goes for approval as soon as it is made.</flux:subheading>
    </div>

    <form wire:submit="submit" class="application-form">
        <flux:card size="sm">
            <flux:heading>Payment</flux:heading>
            <flux:text class="card-header-text">{{ $payments[$purpose]['description'] }}.</flux:text>

            <div class="form-grid card-form">
                @if (count($kinds) > 1)
                    <flux:radio.group wire:model.live="kind" variant="segmented" label="Type">
                        @foreach ($kinds as $key => $label)
                            <flux:radio :value="$key" :label="$label" wire:key="kind-{{ $key }}" />
                        @endforeach
                    </flux:radio.group>
                @endif

                <flux:select wire:model.live="purpose" label="For">
                    @foreach ($payments as $key => $meta)
                        <flux:select.option :value="$key">{{ $meta['label'] }}</flux:select.option>
                    @endforeach
                </flux:select>

                @if ($plksFomema)
                    <flux:field class="span-2">
                        <flux:label>Contractors</flux:label>
                        <flux:select wire:model.live="contractorId" variant="combobox" :filter="false" :placeholder="$contractors->isEmpty() ? 'Search a contractor by name or CLAB ID' : 'Add another contractor'">
                            <x-slot name="input">
                                <flux:select.input wire:model.live.debounce.300ms="contractorSearch" clearable />
                            </x-slot>

                            @foreach ($this->contractorOptions as $option)
                                <flux:select.option :value="(string) $option->id" wire:key="contractor-{{ $option->id }}">{{ $option->name }} · {{ $option->clab_id }}</flux:select.option>
                            @endforeach
                        </flux:select>
                        <flux:error name="contractorIds" />
                        <flux:error name="ticks" :deep="false" />
                    </flux:field>
                @elseif (! $greenCards && ! $replacements && ! $vdr)
                    <flux:field class="span-2" wire:key="renewal-{{ $kind }}">
                        <flux:label :badge="$kind === 'plks' ? 'Optional' : null">{{ \App\Models\PaymentRequest::KINDS[$kind] }} renewal</flux:label>
                        <flux:select wire:model.live="renewalId" variant="combobox" :filter="false"
                            :placeholder="$kind === 'plks' ? 'Every renewal with workers waiting for it' : 'Search the renewal by workorder no. or batch'">
                            <x-slot name="input">
                                <flux:select.input wire:model.live.debounce.300ms="renewalSearch" clearable />
                            </x-slot>

                            @foreach ($this->renewalOptions as $option)
                                <flux:select.option :value="(string) $option->id" wire:key="renewal-{{ $option->id }}">{{ $option->workorder_no }} · {{ $kind === 'plks' ? $option->contractor->name : $option->batchLabel().' · '.$option->nationality }}</flux:select.option>
                            @endforeach
                        </flux:select>
                        <flux:error name="renewalId" />
                    </flux:field>
                @endif

                @if ($setAmount !== null)
                    <flux:field class="span-2">
                        <flux:label>Amount</flux:label>
                        <flux:text>{{ $rm($setAmount) }} a worker{{ $requestFee > 0 ? ', with a '.$rm($requestFee).' convenience fee on each request' : '' }}{{ $purpose === 'green_card' ? ', transferred to you once approved' : '' }}.</flux:text>
                    </flux:field>
                @elseif ($varies)
                    <flux:field class="span-2">
                        <flux:label>Amount</flux:label>
                        <flux:text>
                            {{ match (true) {
                                $vdr && $purpose === 'lanjutan' => 'Each worker\'s PLKS, processing and visa, by nationality, with the levy for Bangladesh. Change one in the list if Immigration charge otherwise.',
                                $purpose === 'lanjutan' => 'Each worker\'s PLKS, processing, visa and levy, by nationality and year of renewal, and the Special Pass on a Special Pass renewal. Change one in the list if Immigration charge otherwise.',
                                $purpose === 'green_card' => 'By the reason for the new card, transferred to you once approved. Change one in the list if CIDB charge otherwise.',
                                default => 'Key in each worker\'s amount in the list: it depends on the appeal tests FOMEMA ask for.',
                            } }}
                        </flux:text>
                    </flux:field>
                @else
                    <flux:input wire:model.live.debounce.400ms="amount" label="Amount a worker (RM)" type="number" step="0.01" min="0" />
                @endif
            </div>
        </flux:card>

        @if ($contractors->isNotEmpty())
            @foreach ($contractors as $key => $contractor)
                @include('livewire.payment-requests.partials.fomema-contractor')
            @endforeach
        @elseif ($plksFomema)
            <flux:card size="sm">
                <flux:text>Add the contractors who paid for their workers' FOMEMA in e-CLAB. One request can have several.</flux:text>
            </flux:card>
        @elseif ($this->groups === [])
            <flux:card size="sm">
                <flux:text>{{ match (true) {
                    $vdr && $purpose === 'lanjutan' => 'No worker waits for a PLKS payment. One shows here once submitted to JIM.',
                    $vdr && $purpose === 'green_card' => 'No worker waits for a green card payment. One shows here once their PLKS is received from JIM.',
                    $vdr => 'No worker waits for this payment. One shows here from their arrival until their PLKS is received.',
                    $replacements => 'No green card replacement waits for a payment. Open one in Renewal > Green Card first.',
                    $kind === 'outsource' && ! $renewal && ! $greenCards => 'Choose the renewal to see its workers.',
                    $greenCards => 'No worker waits for a green card payment. One shows here once their permit is renewed ('.($kind === 'plks' ? 'Received from JIM' : 'ePass received').').',
                    $purpose === 'lanjutan' => 'No worker submitted to FWCMS/JIM waits for a Lanjutan request.',
                    $purpose === 'fomema_appeal' => 'No worker FOMEMA found unfit is waiting for an appeal request.',
                    // A checkup is paid for once FOMEMA started: only the workers registered on FOMEMA
                    $this->unregistered > 0 => 'Start FOMEMA first: a worker goes on a checkup request once registered on FOMEMA, with Record FOMEMA.',
                    default => 'Every worker registered on FOMEMA is on a checkup request already.',
                } }}</flux:text>
            </flux:card>
        @elseif ($greenCards || $vdr)
            @include('livewire.payment-requests.partials.applications', ['applications' => $this->shownApplications()])
        @else
            @include('livewire.outsource-renewals.partials.contractor-tables', ['groups' => $this->groups, 'scope' => "{$kind}-{$purpose}-{$renewalId}", 'live' => true,
                'table' => 'livewire.payment-requests.partials.worker-table', 'hint' => $replacements ? 'Tick those to pay CIDB for.' : null])
            @if ($notRegistered = $this->unregistered)
                <flux:text size="sm">{{ $notRegistered }} {{ str('worker')->plural($notRegistered) }} not registered on FOMEMA yet {{ $notRegistered === 1 ? 'is' : 'are' }} left out: request for them once registered.</flux:text>
            @endif
        @endif

        {{-- The requests SKIM will make, split at RM 50,000 --}}
        @if ($contractors->isNotEmpty() || (! $plksFomema && $this->groups !== []))
            <flux:card size="sm">
                <flux:heading>{{ count($plan) > 1 ? count($plan).' requests' : 'Request' }}</flux:heading>
                @if ($plan === [])
                    <flux:text class="card-header-text">Tick the workers to pay for.</flux:text>
                @else
                    @if (count($plan) > 1)
                        <flux:text class="card-header-text">At most RM {{ number_format(\App\Models\PaymentRequest::LIMIT) }} a request: SKIM splits the workers.</flux:text>
                    @elseif ($room = $this->roomLeft())
                        <flux:text class="card-header-text">At most RM {{ number_format(\App\Models\PaymentRequest::LIMIT) }} a request: {{ $room }}.</flux:text>
                    @endif
                    <div class="item-list payment-plan">
                        @foreach ($plan as $request)
                            <div class="item-row" wire:key="payment-plan-{{ $loop->index }}">
                                <div class="item-row-text">
                                    <flux:text variant="strong">{{ count($request['contractors']) === 1 ? array_key_first($request['contractors']) : count($request['contractors']).' contractors' }} <span class="beside-name">{{ $request['count'] }} {{ str('worker')->plural($request['count']) }}</span></flux:text>
                                    @if (count($request['contractors']) > 1)
                                        <flux:text size="sm">{{ collect($request['contractors'])->map(fn (int $count, string $name) => "{$name} ({$count})")->join(', ') }}</flux:text>
                                    @endif
                                    @if ($request['fee'] > 0)
                                        <flux:text size="sm">With the {{ $rm($request['fee']) }} fee</flux:text>
                                    @endif
                                </div>
                                <flux:text variant="strong" class="tabular">{{ $rm($request['total']) }}</flux:text>
                            </div>
                        @endforeach
                    </div>
                @endif
            </flux:card>
        @endif

        {{-- With several contractors, what is wrong may be on a card far above --}}
        @php $toPutRight = $contractors->filter(fn ($contractor, string $key) => $errors->hasAny(["paymentRefs.{$key}", "ticks.{$key}"]))->pluck('name'); @endphp
        @if ($contractors->count() > 1 && $toPutRight->isNotEmpty())
            <flux:error message="Not sent yet: see {{ $toPutRight->join(', ', ' and ') }} above." />
        @endif

        <div class="settings-actions">
            <flux:button variant="filled" :href="$backUrl" wire:navigate>Cancel</flux:button>
            <flux:button type="submit" variant="primary" :disabled="$tickedIds === []">Send for approval</flux:button>
        </div>
    </form>
</div>
