{{-- Renewal > Outsource renewal > Record FOMEMA: registered, a result, or an appeal, for the workers ticked, a card a contractor --}}
<div class="list-page">
    @php
        $backUrl = route('outsource-renewals.show', $renewal);
        $groups = $this->groups;
    @endphp

    <x-breadcrumbs :items="[
        ['label' => 'Renewal'],
        ['label' => 'Outsource Renewal', 'href' => route('outsource-renewals.index')],
        ['label' => 'Renewal Details', 'href' => $backUrl],
        ['label' => 'Record FOMEMA'],
    ]" />

    <div>
        <flux:heading size="xl" level="1">Record FOMEMA</flux:heading>
        <div class="identity-line">
            <flux:text variant="strong">{{ $renewal->workorder_no }}</flux:text>
            <flux:text class="identity-sep" aria-hidden="true">·</flux:text>
            <flux:text>{{ $renewal->batchLabel() }}</flux:text>
            <flux:badge size="sm">{{ $renewal->nationality }}</flux:badge>
        </div>
    </div>

    <form wire:submit="submit" class="application-form">
        <flux:card size="sm">
            <div class="card-header">
                <div>
                    <flux:heading>What to record</flux:heading>
                    <div class="card-header-text">
                        <flux:text inline>For the workers ticked below.</flux:text>
                        <x-info about="FOMEMA">
                            <p>CLAB does the FOMEMA medical. Register the workers on the FOMEMA portal, then key in each result here.</p>
                            <p>Only a worker found suitable can be submitted on FWCMS.</p>
                            <p>Unfit, or unfit after an appeal, the worker goes home (COM), processed in e-CLAB. A worker can appeal once.</p>
                        </x-info>
                    </div>
                </div>
            </div>

            <div class="form-grid card-form">
                <flux:select wire:model.live="action" label="What">
                    @foreach (\App\Models\OutsourceRenewal::FOMEMA_ACTIONS as $key => $meta)
                        <flux:select.option :value="$key">{{ $meta['label'] }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:date-picker wire:model="date" label="Date" :max="today()->toDateString()" />
                @if ($action === 'registered')
                    <flux:input wire:model="clinic" label="Clinic" badge="Optional" />
                @elseif ($action === 'unfit')
                    <flux:field>
                        <flux:label>Reason</flux:label>
                        <flux:autocomplete wire:model="unfitReason" placeholder="Choose or type a reason">
                            @foreach (\App\Support\OptionLists::values('fomema-unfit-reasons') as $option)
                                <flux:autocomplete.item>{{ $option }}</flux:autocomplete.item>
                            @endforeach
                        </flux:autocomplete>
                        <flux:description>For every worker ticked. Record workers unfit for different reasons one reason at a time.</flux:description>
                        <flux:error name="unfitReason" />
                    </flux:field>
                @endif
            </div>
        </flux:card>

        @if ($groups === [])
            <flux:card size="sm">
                <flux:text>No worker can have this recorded now.</flux:text>
            </flux:card>
        @else
            @include('livewire.outsource-renewals.partials.contractor-tables', ['scope' => $action])
        @endif

        <div class="settings-actions">
            <flux:button variant="filled" :href="$backUrl" wire:navigate>Cancel</flux:button>
            <flux:button type="submit" variant="primary" :disabled="$groups === []">Record</flux:button>
        </div>
    </form>
</div>
