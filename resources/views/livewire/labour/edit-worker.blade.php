{{-- Labour > All labours > Labour details > Edit: the worker's details, one card per section (EditWorker::SECTIONS).
     Actions > Edit worker on the details page opens it scrolled to the first card of the tab being looked at.
     Save changes lists the changes to confirm, and leaving with changes not saved asks first (ConfirmsChanges). --}}
<div class="list-page" @if ($focus) x-data x-init="$nextTick(() => document.getElementById('section-{{ $focus }}')?.scrollIntoView({ block: 'start' }))" @endif>
    @php
        $labels = \App\Livewire\Labour\EditWorker::LABELS;
        $tradeLabels = \App\Livewire\Labour\EditWorker::ROWS['work_trades']['labels'];
        $accountLabels = \App\Livewire\Labour\EditWorker::ROWS['bank_accounts']['labels'];
        $sections = \App\Livewire\Labour\EditWorker::SECTIONS;
        $backUrl = $this->backUrl();
    @endphp

    <x-breadcrumbs :items="[
        ['label' => 'Labour'],
        ['label' => 'All Labours', 'href' => route('labour.workers')],
        ['label' => 'Labour Details', 'href' => $backUrl],
        ['label' => 'Edit'],
    ]" />

    <div class="list-header">
        <div>
            <flux:heading size="xl" level="1">Edit Worker</flux:heading>
            <div class="identity-line">
                <flux:text variant="strong">{{ $worker->name }}</flux:text>
                <flux:text class="identity-sep" aria-hidden="true">·</flux:text>
                <flux:text variant="strong">{{ $worker->passport_no }}</flux:text>
                <flux:text class="identity-sep" aria-hidden="true">·</flux:text>
                <flux:text>{{ $worker->contractor->name }}</flux:text>
            </div>
        </div>

        <div class="detail-actions">
            <flux:button variant="filled" :href="$backUrl" wire:navigate>Cancel</flux:button>
            <flux:button variant="primary" wire:click="review">Save changes</flux:button>
        </div>
    </div>

    <form wire:submit="review" class="application-form">
        <flux:card size="sm" id="section-personal" class="edit-section">
            <flux:heading>{{ $sections['personal']['title'] }}</flux:heading>
            <div class="form-grid card-form">
                <flux:field class="span-2">
                    <flux:label>{{ $labels['name'] }}</flux:label>
                    <flux:input wire:model="form.name" />
                    <flux:error name="form.name" />
                </flux:field>
                <flux:select wire:model="form.gender" variant="listbox" :label="$labels['gender']" placeholder="Choose">
                    @foreach (\App\Models\Worker::GENDERS as $key => $label)
                        <flux:select.option :value="$key">{{ $label }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:date-picker wire:model="form.date_of_birth" :label="$labels['date_of_birth']" :max="today()->subYears(18)->toDateString()" selectable-header />
                <flux:input wire:model="form.place_of_birth" :label="$labels['place_of_birth']" />
                <flux:select wire:model="form.nationality" variant="listbox" searchable :label="$labels['nationality']" placeholder="Choose">
                    @foreach (\App\Support\OptionLists::values('nationalities', $worker->nationality) as $country)
                        <flux:select.option :value="$country">{{ $country }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:phone wire:model="form.phone" :label="$labels['phone']" country="MY" :country-order="['MY']" :countries="\App\Support\PhoneNumber::countries()" />
                <flux:input wire:model="form.email" type="email" :label="$labels['email']" />
                <flux:field class="span-2">
                    <flux:label>{{ $labels['address_line1'] }}</flux:label>
                    <flux:input wire:model="form.address_line1" />
                    <flux:error name="form.address_line1" />
                </flux:field>
                <flux:input wire:model="form.address_line2" :label="$labels['address_line2']" />
                <flux:input wire:model="form.address_line3" :label="$labels['address_line3']" placeholder="Town" />
                <flux:input wire:model="form.postcode" :label="$labels['postcode']" maxlength="5" />
                <flux:select wire:model="form.state" variant="listbox" :label="$labels['state']" placeholder="Choose" clearable>
                    @foreach (\App\Models\Worker::STATES as $state)
                        <flux:select.option :value="$state">{{ $state }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:field class="span-2">
                    <flux:label>{{ $labels['home_address'] }}</flux:label>
                    <flux:input wire:model="form.home_address" />
                    <flux:description>In the worker's own country.</flux:description>
                    <flux:error name="form.home_address" />
                </flux:field>
            </div>
        </flux:card>

        {{-- Typed over, a field is a mistake put right. New passport, New permit: a row for the new one, saved as the
             worker's with the one it replaces kept among the past ones (EditWorker::NEW_ENTRIES). --}}
        @php
            $newPassportLabels = \App\Livewire\Labour\EditWorker::NEW_ENTRIES['new_passport']['labels'];
            $newPermitLabels = \App\Livewire\Labour\EditWorker::NEW_ENTRIES['new_permit']['labels'];
        @endphp
        <flux:card size="sm" id="section-passport" class="edit-section">
            <div class="card-header">
                <div>
                    <flux:heading>{{ $sections['passport']['title'] }}</flux:heading>
                    <flux:text class="card-header-text">Type over a field to correct a mistake. A new passport or a renewed permit is added with its button: the one it replaces is kept among the past passports and permits.</flux:text>
                </div>
                <div class="card-header-actions">
                    <flux:button size="sm" wire:click="addRow('new_passport')" :disabled="! empty($form['new_passport'])">New passport</flux:button>
                    <flux:button size="sm" wire:click="addRow('new_permit')" :disabled="! empty($form['new_permit'])">New permit</flux:button>
                </div>
            </div>

            <div class="form-grid card-form">
                <flux:input wire:model="form.passport_no" :label="$labels['passport_no']" />
                <flux:input wire:model="form.old_passport_no" :label="$labels['old_passport_no']" />
                <flux:input wire:model="form.passport_issue_place" :label="$labels['passport_issue_place']" />
                <flux:date-picker wire:model="form.passport_expires_at" :label="$labels['passport_expires_at']" selectable-header />
                <flux:input wire:model="form.permit_no" :label="$labels['permit_no']" placeholder="e.g. EP900516228180525F09" />
                <flux:date-picker wire:model="form.permit_expires_at" :label="$labels['permit_expires_at']" :max="\App\Models\Worker::latestPermitExpiry($worker->permit_expires_at)->toDateString()" selectable-header clearable />
                <flux:date-picker wire:model="form.entered_at" :label="$labels['entered_at']" :max="today()->toDateString()" selectable-header clearable />
            </div>

            @foreach ($form['new_passport'] ?? [] as $i => $entry)
                <div class="entry-row new-entry" wire:key="new-passport-{{ $entry['key'] }}">
                    <div class="entry-fields entry-fields-passport">
                        <flux:field>
                            <flux:label class="entry-label">{{ $newPassportLabels['passport_no'] }}</flux:label>
                            <flux:input wire:model="form.new_passport.{{ $i }}.passport_no" />
                            <flux:error name="form.new_passport.{{ $i }}.passport_no" />
                        </flux:field>
                        <flux:field>
                            <flux:label class="entry-label">{{ $newPassportLabels['issue_place'] }}</flux:label>
                            <flux:input wire:model="form.new_passport.{{ $i }}.issue_place" />
                            <flux:error name="form.new_passport.{{ $i }}.issue_place" />
                        </flux:field>
                        <flux:field>
                            <flux:label class="entry-label">{{ $newPassportLabels['expires_at'] }}</flux:label>
                            <flux:date-picker wire:model="form.new_passport.{{ $i }}.expires_at" :min="today()->addDay()->toDateString()" selectable-header />
                            <flux:error name="form.new_passport.{{ $i }}.expires_at" />
                        </flux:field>
                        <flux:field>
                            <flux:label class="entry-label" badge="Optional">{{ $newPassportLabels['reason'] }}</flux:label>
                            @include('livewire.labour.partials.passport-reason', ['model' => "form.new_passport.{$i}.reason"])
                            <flux:error name="form.new_passport.{{ $i }}.reason" />
                        </flux:field>
                    </div>
                    <flux:button size="sm" variant="ghost" icon="trash" class="entry-remove" wire:click="removeRow('new_passport', '{{ $entry['key'] }}')" aria-label="Remove the new passport" />
                </div>
            @endforeach

            @foreach ($form['new_permit'] ?? [] as $i => $entry)
                <div class="entry-row new-entry" wire:key="new-permit-{{ $entry['key'] }}">
                    <div class="entry-fields entry-fields-permit">
                        <flux:field>
                            <flux:label class="entry-label">{{ $newPermitLabels['permit_no'] }}</flux:label>
                            <flux:input wire:model="form.new_permit.{{ $i }}.permit_no" :placeholder="$worker->permit_no ? 'Blank if still '.$worker->permit_no : 'e.g. EP900516228180525F09'" />
                            <flux:error name="form.new_permit.{{ $i }}.permit_no" />
                        </flux:field>
                        <flux:field>
                            <flux:label class="entry-label">{{ $newPermitLabels['expires_at'] }}</flux:label>
                            <flux:date-picker wire:model="form.new_permit.{{ $i }}.expires_at" selectable-header />
                            <flux:error name="form.new_permit.{{ $i }}.expires_at" />
                        </flux:field>
                    </div>
                    <flux:button size="sm" variant="ghost" icon="trash" class="entry-remove" wire:click="removeRow('new_permit', '{{ $entry['key'] }}')" aria-label="Remove the new permit" />
                </div>
            @endforeach
        </flux:card>

        <flux:card size="sm" id="section-kin" class="edit-section">
            <flux:heading>{{ $sections['kin']['title'] }}</flux:heading>
            <div class="form-grid card-form">
                <flux:input wire:model="form.next_of_kin_name" :label="$labels['next_of_kin_name']" />
                <flux:input wire:model="form.next_of_kin_relationship" :label="$labels['next_of_kin_relationship']" placeholder="e.g. Father" />
                {{-- Starts on the worker's home country; one in Malaysia is picked like any other --}}
                <flux:phone wire:model="form.next_of_kin_phone" :label="$labels['next_of_kin_phone']" :country="\App\Support\PhoneNumber::countryFor($worker->nationality)" :country-order="[\App\Support\PhoneNumber::countryFor($worker->nationality), 'MY']" :countries="\App\Support\PhoneNumber::countries()" />
            </div>
        </flux:card>

        <flux:card size="sm" id="section-bank" class="edit-section">
            <div class="card-header">
                <div>
                    <flux:heading>{{ $sections['bank']['title'] }}</flux:heading>
                    <flux:text class="card-header-text">Each of the worker's bank accounts, then the bank draft, SOCSO and EPF.</flux:text>
                </div>
                <flux:button size="sm" wire:click="addRow('bank_accounts')">Add account</flux:button>
            </div>

            @php $bankOptions = \App\Support\OptionLists::values('banks', $worker->bankAccounts->pluck('bank_name')->all()); @endphp
            @forelse ($form['bank_accounts'] ?? [] as $i => $account)
                <div class="entry-row" wire:key="account-{{ $account['key'] }}">
                    <div class="entry-fields entry-fields-account">
                        <flux:field>
                            <flux:label class="entry-label">{{ $accountLabels['bank_name'] }}</flux:label>
                            <flux:select wire:model="form.bank_accounts.{{ $i }}.bank_name" variant="listbox" searchable placeholder="Choose a bank">
                                @foreach ($bankOptions as $bank)
                                    <flux:select.option :value="$bank">{{ $bank }}</flux:select.option>
                                @endforeach
                            </flux:select>
                            <flux:error name="form.bank_accounts.{{ $i }}.bank_name" />
                        </flux:field>
                        <flux:field>
                            <flux:label class="entry-label">{{ $accountLabels['account_no'] }}</flux:label>
                            <flux:input wire:model="form.bank_accounts.{{ $i }}.account_no" />
                            <flux:error name="form.bank_accounts.{{ $i }}.account_no" />
                        </flux:field>
                        <flux:field>
                            <flux:label class="entry-label">{{ $accountLabels['holder_name'] }}</flux:label>
                            <flux:input wire:model="form.bank_accounts.{{ $i }}.holder_name" placeholder="Name on the account" />
                            <flux:error name="form.bank_accounts.{{ $i }}.holder_name" />
                        </flux:field>
                    </div>
                    <flux:button size="sm" variant="ghost" icon="trash" class="entry-remove" wire:click="removeRow('bank_accounts', '{{ $account['key'] }}')"
                        aria-label="Remove account {{ $account['account_no'] ?: ($i + 1) }}" />
                </div>
            @empty
                <flux:text class="entry-none">No bank account on record. Add each account the worker has.</flux:text>
            @endforelse

            <div class="form-grid card-form">
                <flux:input wire:model="form.bank_draft_no" :label="$labels['bank_draft_no']" />
                <flux:input wire:model="form.socso_no" :label="$labels['socso_no']" />
                <flux:input wire:model="form.kwsp_no" :label="$labels['kwsp_no']" />
            </div>
        </flux:card>

        <flux:card size="sm" id="section-skill" class="edit-section">
            <div class="card-header">
                <div>
                    <flux:heading>{{ $sections['skill']['title'] }}</flux:heading>
                    <flux:text class="card-header-text">Each trade, with its skill certificate (SKK) once accredited. Leave the date and certificate no. blank if not.</flux:text>
                </div>
                <flux:button size="sm" wire:click="addRow('work_trades')">Add trade</flux:button>
            </div>

            @php $tradeOptions = \App\Support\OptionLists::codes('work-trades', $worker->tradeCodes()); @endphp
            @forelse ($form['work_trades'] ?? [] as $i => $trade)
                <div class="entry-row" wire:key="trade-{{ $trade['key'] }}">
                    <div class="entry-fields entry-fields-trade">
                        <flux:field>
                            <flux:label class="entry-label">{{ $tradeLabels['code'] }}</flux:label>
                            <flux:select wire:model="form.work_trades.{{ $i }}.code" variant="listbox" searchable placeholder="Choose a trade">
                                @foreach ($tradeOptions as $code => $name)
                                    <flux:select.option :value="$code">{{ $code === $name ? $code : $code.' – '.$name }}</flux:select.option>
                                @endforeach
                            </flux:select>
                            <flux:error name="form.work_trades.{{ $i }}.code" />
                        </flux:field>
                        <flux:field>
                            <flux:label class="entry-label">{{ $tradeLabels['accredited_at'] }}</flux:label>
                            <flux:date-picker wire:model="form.work_trades.{{ $i }}.accredited_at" :max="today()->toDateString()" selectable-header clearable />
                            <flux:error name="form.work_trades.{{ $i }}.accredited_at" />
                        </flux:field>
                        <flux:field>
                            <flux:label class="entry-label">{{ $tradeLabels['certificate_no'] }}</flux:label>
                            <flux:input wire:model="form.work_trades.{{ $i }}.certificate_no" placeholder="e.g. SKK/GW/2026/00012" />
                            <flux:error name="form.work_trades.{{ $i }}.certificate_no" />
                        </flux:field>
                    </div>
                    <flux:button size="sm" variant="ghost" icon="trash" class="entry-remove" wire:click="removeRow('work_trades', '{{ $trade['key'] }}')"
                        aria-label="Remove trade {{ $trade['code'] ?: ($i + 1) }}" />
                </div>
            @empty
                <flux:text class="entry-none">No trades on record. Add each trade the worker has.</flux:text>
            @endforelse
        </flux:card>

        <flux:card size="sm" id="section-green_card" class="edit-section">
            <flux:heading>{{ $sections['green_card']['title'] }}</flux:heading>
            <div class="form-grid card-form">
                <flux:date-picker wire:model="form.green_card_expires_at" :label="$labels['green_card_expires_at']" placeholder="Blank if not registered" selectable-header clearable />
            </div>
        </flux:card>

        <flux:card size="sm" id="section-employment" class="edit-section">
            <flux:heading>{{ $sections['employment']['title'] }}</flux:heading>
            <flux:text class="card-header-text">The employer changes only by local transfer, and the status only through Change status.</flux:text>
            <div class="form-grid card-form">
                <flux:select wire:model="form.type" variant="listbox" :label="$labels['type']">
                    @foreach (\App\Models\Worker::TYPES as $key => $label)
                        <flux:select.option :value="$key">{{ $label }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:date-picker wire:model="form.contract_expires_at" :label="$labels['contract_expires_at']" selectable-header clearable />
                <flux:input wire:model="form.salary" type="number" step="0.01" min="0" :label="$labels['salary']" />
                <flux:field class="span-2">
                    <flux:label>{{ $labels['recruiter_id'] }}</flux:label>
                    <flux:select wire:model="form.recruiter_id" variant="listbox" searchable placeholder="Choose a recruiter" clearable>
                        @foreach ($this->recruiterOptions() as $recruiter)
                            <flux:select.option :value="(string) $recruiter->id" wire:key="recruiter-{{ $recruiter->id }}">{{ $recruiter->optionLabel() }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:error name="form.recruiter_id" />
                </flux:field>
                <flux:input wire:model="form.person_in_charge" :label="$labels['person_in_charge']" />
                <flux:switch wire:model.live="form.jtk_submitted" :label="$labels['jtk_submitted']" align="left" />
                @if ($form['jtk_submitted'] ?? false)
                    <flux:input wire:model="form.jtk_reference_no" :label="$labels['jtk_reference_no']" placeholder="e.g. JTK/60K/2023/01234" />
                @endif
            </div>
        </flux:card>

        <div class="settings-actions">
            <flux:button variant="filled" :href="$backUrl" wire:navigate>Cancel</flux:button>
            <flux:button type="submit" variant="primary">Save changes</flux:button>
        </div>
    </form>

    <x-confirm-changes :changes="$this->changeList" />
    <x-unsaved-changes :saved="$saved" what="this worker" />
</div>
