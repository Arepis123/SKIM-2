{{-- Renewal > Outsource renewal > Request payment: FOMEMA (a checkup or an appeal) or Lanjutan, for the workers ticked,
     a card a contractor, then the requests SKIM will make --}}
<div class="list-page">
    @php
        $backUrl = route('outsource-renewals.show', ['renewal' => $renewal, 'tab' => 'payments']);
        $groups = $this->groups;
        $plan = $this->plan;
        $setAmount = \App\Models\PaymentRequest::setAmount($purpose);
        $requestFee = \App\Models\PaymentRequest::requestFee($purpose);
        $eachAmount = \App\Models\PaymentRequest::amountsVary($purpose);
        $notRegistered = $this->unregistered;
        $title = $this->isFomema() ? 'Request FOMEMA Payment' : 'Request '.\App\Models\PaymentRequest::PURPOSES[$purpose]['label'].' Payment';
    @endphp

    <x-breadcrumbs :items="[
        ['label' => 'Renewal'],
        ['label' => 'Outsource Renewal', 'href' => route('outsource-renewals.index')],
        ['label' => 'Renewal Details', 'href' => $backUrl],
        ['label' => $title],
    ]" />

    <div>
        <flux:heading size="xl" level="1">{{ $title }}</flux:heading>
        <div class="identity-line">
            <flux:text variant="strong">{{ $renewal->workorder_no }}</flux:text>
            <flux:text class="identity-sep" aria-hidden="true">·</flux:text>
            <flux:text>{{ $renewal->batchLabel() }}</flux:text>
            <flux:badge size="sm">{{ $renewal->nationality }}</flux:badge>
        </div>
    </div>

    <form wire:submit="submit" class="application-form">
        <flux:card size="sm">
            <flux:heading>Payment</flux:heading>
            <flux:text class="card-header-text">{{ \App\Models\PaymentRequest::PURPOSES[$purpose]['description'] }}.</flux:text>

            <div class="form-grid card-form">
                {{-- One FOMEMA button: a checkup or an appeal is chosen here --}}
                @if ($this->isFomema())
                    <flux:radio.group wire:model.live="purpose" variant="segmented" label="For">
                        @foreach (\App\Models\PaymentRequest::FOMEMA_PURPOSES as $key)
                            <flux:radio :value="$key" :label="\App\Models\PaymentRequest::PURPOSES[$key]['choice']" />
                        @endforeach
                    </flux:radio.group>
                @endif

                @if ($setAmount !== null)
                    <flux:field>
                        <flux:label>Amount</flux:label>
                        <flux:text>RM {{ number_format($setAmount, 2) }} a worker{{ $requestFee > 0 ? ', with a RM '.number_format($requestFee, 2).' convenience fee on each request' : '' }}.</flux:text>
                    </flux:field>
                @elseif ($eachAmount)
                    <flux:field>
                        <flux:label>Amount</flux:label>
                        <flux:text>Key in each worker's amount in the list: it depends on the appeal tests FOMEMA ask for.</flux:text>
                    </flux:field>
                @else
                    <flux:input wire:model.live.debounce.400ms="amount" label="Amount a worker (RM)" type="number" step="0.01" min="0" />
                @endif
            </div>
        </flux:card>

        @if ($groups === [])
            {{-- A FOMEMA checkup is paid for once FOMEMA started: only the workers registered on FOMEMA --}}
            <flux:card size="sm">
                <flux:text>{{ match (true) {
                    $purpose === 'lanjutan' => 'No worker is submitted on FWCMS without a request yet.',
                    $purpose === 'fomema_appeal' => 'No worker FOMEMA found unfit is waiting for an appeal request.',
                    $notRegistered > 0 => 'Start FOMEMA first: a worker goes on a checkup request once registered on FOMEMA, with Record FOMEMA.',
                    default => 'Every worker registered on FOMEMA is on a checkup request already.',
                } }}</flux:text>
            </flux:card>
        @else
            @include('livewire.outsource-renewals.partials.contractor-tables', ['scope' => $purpose, 'live' => true, 'amounts' => $eachAmount,
                'tickedIds' => collect($ticks)->flatten()->map(fn ($id) => (string) $id)->all()])
            @if ($notRegistered)
                <flux:text size="sm">{{ $notRegistered }} {{ str('worker')->plural($notRegistered) }} not registered on FOMEMA yet {{ $notRegistered === 1 ? 'is' : 'are' }} left out: request for them once registered.</flux:text>
            @endif

            {{-- The requests SKIM will make, split at RM 50,000 --}}
            <flux:card size="sm">
                <flux:heading>{{ count($plan) > 1 ? count($plan).' requests' : 'Request' }}</flux:heading>
                @if ($plan === [])
                    <flux:text class="card-header-text">Tick the workers to pay for.</flux:text>
                @else
                    @if (count($plan) > 1)
                        <flux:text class="card-header-text">At most RM {{ number_format(\App\Models\PaymentRequest::LIMIT) }} a request: SKIM splits the workers.</flux:text>
                    @endif
                    <div class="item-list payment-plan">
                        @foreach ($plan as $request)
                            <div class="item-row" wire:key="payment-plan-{{ $loop->index }}">
                                <div class="item-row-text">
                                    <flux:text variant="strong">{{ $request['contractor'] ?? 'More than one contractor' }} <span class="beside-name">{{ $request['count'] }} {{ str('worker')->plural($request['count']) }}</span></flux:text>
                                    @if ($request['fee'] > 0)
                                        <flux:text size="sm">With the RM {{ number_format($request['fee'], 2) }} fee</flux:text>
                                    @endif
                                </div>
                                <flux:text variant="strong" class="tabular">RM {{ number_format($request['total'], 2) }}</flux:text>
                            </div>
                        @endforeach
                    </div>
                @endif
            </flux:card>
        @endif

        <div class="settings-actions">
            <flux:button variant="filled" :href="$backUrl" wire:navigate>Cancel</flux:button>
            <flux:button type="submit" variant="primary" :disabled="$groups === []">Send for approval</flux:button>
        </div>
    </form>
</div>
