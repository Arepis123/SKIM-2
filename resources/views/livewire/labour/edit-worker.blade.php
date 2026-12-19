{{-- Labour > All labours > Labour details > Edit: the worker's details, one card per section (EditWorker::SECTIONS).
     Actions > Edit worker on the details page opens it scrolled to the first card of the tab being looked at.
     Save changes lists the changes to confirm, and leaving with changes not saved asks first (ConfirmsChanges). --}}
<div class="list-page" @if ($focus) x-data x-init="$nextTick(() => document.getElementById('section-{{ $focus }}')?.scrollIntoView({ block: 'start' }))" @endif>
    @php
        $labels = \App\Livewire\Labour\EditWorker::LABELS;
        $sections = \App\Livewire\Labour\EditWorker::SECTIONS;
        $backUrl = $this->backUrl();
    @endphp

    <x-breadcrumbs :items="[
        ['label' => 'Labour'],
        ['label' => 'All labours', 'href' => route('labour.workers')],
        ['label' => 'Labour details', 'href' => $backUrl],
        ['label' => 'Edit'],
    ]" />

    <div class="list-header">
        <div>
            <flux:heading size="xl" level="1">Edit worker</flux:heading>
            <div class="identity-line">
                <flux:text variant="strong">{{ $worker->name }}</flux:text>
                <flux:text class="identity-sep" aria-hidden="true">·</flux:text>
                <flux:text variant="strong">{{ $worker->passport_no }}</flux:text>
                <flux:text class="identity-sep" aria-hidden="true">·</flux:text>
                <flux:text>{{ $worker->contractor->name }}</flux:text>
            </div>
        </div>

        <div class="detail-actions">
            <flux:button variant="ghost" :href="$backUrl" wire:navigate>Cancel</flux:button>
            <flux:button variant="primary" icon="check" wire:click="review">Save changes</flux:button>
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

        <flux:card size="sm" id="section-passport" class="edit-section">
            <flux:heading>{{ $sections['passport']['title'] }}</flux:heading>
            <flux:text class="card-header-text">A new passport no. moves the current one to Old passport no.</flux:text>
            <div class="form-grid card-form">
                <flux:input wire:model="form.passport_no" :label="$labels['passport_no']" />
                <flux:input wire:model="form.old_passport_no" :label="$labels['old_passport_no']" />
                <flux:input wire:model="form.passport_issue_place" :label="$labels['passport_issue_place']" />
                <flux:date-picker wire:model="form.passport_expires_at" :label="$labels['passport_expires_at']" selectable-header />
                <flux:input wire:model="form.permit_no" :label="$labels['permit_no']" placeholder="e.g. EP900516228180525F09" />
                <flux:date-picker wire:model="form.permit_expires_at" :label="$labels['permit_expires_at']" :max="\App\Models\Worker::latestPermitExpiry($worker->permit_expires_at)->toDateString()" selectable-header clearable />
                <flux:date-picker wire:model="form.entered_at" :label="$labels['entered_at']" :max="today()->toDateString()" selectable-header clearable />
            </div>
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
            <flux:heading>{{ $sections['bank']['title'] }}</flux:heading>
            <div class="form-grid card-form">
                <flux:select wire:model="form.bank_name" variant="listbox" searchable :label="$labels['bank_name']" placeholder="Choose a bank" clearable>
                    @foreach (\App\Support\OptionLists::values('banks', $worker->bank_name) as $bank)
                        <flux:select.option :value="$bank">{{ $bank }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:input wire:model="form.bank_account_no" :label="$labels['bank_account_no']" />
                <flux:input wire:model="form.bank_draft_no" :label="$labels['bank_draft_no']" />
                <flux:input wire:model="form.socso_no" :label="$labels['socso_no']" />
                <flux:input wire:model="form.kwsp_no" :label="$labels['kwsp_no']" />
            </div>
        </flux:card>

        <flux:card size="sm" id="section-skill" class="edit-section">
            <flux:heading>{{ $sections['skill']['title'] }}</flux:heading>
            <div class="form-grid card-form">
                <flux:select wire:model="form.work_trade" variant="listbox" searchable :label="$labels['work_trade']" placeholder="Choose a trade" clearable>
                    @foreach (\App\Support\OptionLists::codes('work-trades', $worker->work_trade) as $code => $trade)
                        <flux:select.option :value="$code">{{ $code }} – {{ $trade }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:date-picker wire:model="form.scc_accredited_at" :label="$labels['scc_accredited_at']" :max="today()->toDateString()" selectable-header clearable />
                <flux:input wire:model="form.scc_ref_no" :label="$labels['scc_ref_no']" placeholder="Blank if not accredited" />
            </div>
        </flux:card>

        <flux:card size="sm" id="section-green_card" class="edit-section">
            <flux:heading>{{ $sections['green_card']['title'] }}</flux:heading>
            <div class="form-grid card-form">
                <flux:input wire:model="form.green_card_no" :label="$labels['green_card_no']" placeholder="Blank if not registered" />
                <flux:date-picker wire:model="form.green_card_expires_at" :label="$labels['green_card_expires_at']" selectable-header clearable />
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
            <flux:button variant="ghost" :href="$backUrl" wire:navigate>Cancel</flux:button>
            <flux:button type="submit" variant="primary" icon="check">Save changes</flux:button>
        </div>
    </form>

    <x-confirm-changes :changes="$this->changeList" />
    <x-unsaved-changes :saved="$saved" what="this worker" />
</div>
