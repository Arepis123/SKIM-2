{{-- Labour > All labours > Labour details: same layout as Contractor details --}}
<div class="list-page">
    <x-breadcrumbs :items="[
        ['label' => 'Labour'],
        ['label' => 'All labours', 'href' => auth()->user()->can('staff') ? route('labour.workers') : null],
        ['label' => 'Labour details'],
    ]" />

    {{-- Header --}}
    <div class="list-header">
        <div class="flex items-center gap-4">
            @if ($worker->photo)
                {{-- Click the photo to see it larger --}}
                <flux:modal.trigger name="photo-view">
                    <flux:avatar as="button" size="lg" :src="$worker->photoUrl()" :name="$worker->name" :initials="$worker->initials()" tooltip="View photo" aria-label="View photo of {{ $worker->name }}" />
                </flux:modal.trigger>
            @else
                <flux:avatar size="lg" :name="$worker->name" :initials="$worker->initials()" />
            @endif
            <div>
                <flux:heading size="xl">Labour details</flux:heading>
                {{-- Who this page is about: visible on every tab --}}
                <div class="identity-line">
                    <flux:text variant="strong">{{ $worker->name }}</flux:text>
                    <flux:text class="identity-sep" aria-hidden="true">·</flux:text>
                    <flux:text variant="strong">{{ $worker->passport_no }}</flux:text>
                    <flux:badge size="sm" :color="$worker->statusColor()">{{ $worker->statusLabel() }}</flux:badge>
                    @if ($worker->contractor?->isClab())
                        <flux:badge size="sm" color="teal" icon="building">Held by CLAB</flux:badge>
                    @endif
                    @cannot('staff')
                        <flux:badge size="sm" icon="eye">View only</flux:badge>
                    @endcannot
                </div>
            </div>
        </div>

        @cannot('staff')
            <flux:button icon="building" :href="route('contractors.show', ['contractor' => $worker->contractor, 'tab' => 'workers'])" wire:navigate>View contractor</flux:button>
        @else
        <flux:dropdown position="bottom" align="end">
            <flux:button icon:trailing="chevron-down">Actions</flux:button>
            <flux:menu>
                <flux:menu.item icon="refresh-cw" :href="route('labour.change-status', ['worker' => $worker->id])" wire:navigate>Change status</flux:menu.item>
                <flux:menu.item icon="calendar" :href="route('labour.leave', ['apply' => $worker->id])" wire:navigate>Apply for leave</flux:menu.item>
                <flux:modal.trigger name="worker-photo">
                    <flux:menu.item icon="image-up">{{ $worker->photo ? 'Change photo' : 'Add photo' }}</flux:menu.item>
                </flux:modal.trigger>
                <flux:menu.separator />
                <flux:menu.item icon="building" :href="route('contractors.show', ['contractor' => $worker->contractor, 'tab' => 'workers'])" wire:navigate>View contractor</flux:menu.item>
            </flux:menu>
        </flux:dropdown>
        @endcannot
    </div>

    {{-- Key figures --}}
    @php
        [$permitState, $permitTone] = \App\Livewire\Labour\WorkerDetails::validity($worker->permit_expires_at);
        [$passportState, $passportTone] = \App\Livewire\Labour\WorkerDetails::validity($worker->passport_expires_at);
        $expiryText = fn ($date) => match (true) {
            ! $date => 'No expiry date on record',
            $date->isPast() => 'Expired '.$date->format('d M Y'),
            default => 'Expires '.$date->format('d M Y'),
        };
    @endphp
    <flux:card class="stat-strip">
        <x-stat label="Movement status" icon="user-check" color="teal" :value="$worker->substatusLabel()">
            {{ $worker->statusLabel() }} · {{ $worker->typeLabel() }} worker
        </x-stat>

        <x-stat label="Work permit (PLKS)" icon="id-card" color="blue" :value="$permitState" :tone="$permitTone">
            {{ $expiryText($worker->permit_expires_at) }}
        </x-stat>

        <x-stat label="Passport" icon="book-user" color="violet" :value="$passportState" :tone="$passportTone">
            {{ $expiryText($worker->passport_expires_at) }}
        </x-stat>

        @php
            $workLimit = $worker->workLimitDate();
            $workLimitTone = $worker->workLimitTone();
        @endphp
        <x-stat label="In Malaysia" icon="plane-landing" color="amber" :value="$worker->yearsInMalaysia() ?? '—'"
            :tone="match ($workLimitTone) { 'over' => 'expired', 'soon' => 'soon', default => null }">
            {{ match (true) { ! $workLimit => 'No entry date on record', (bool) $workLimitTone => '13-year limit '.$workLimit->format('d M Y'), default => 'Entered '.$worker->entered_at->format('d M Y') } }}
        </x-stat>
    </flux:card>

    {{-- Foreign workers may work in Malaysia for 13 years from entry (Worker::MAX_YEARS_IN_MALAYSIA). Staff can close it for this visit. --}}
    @if ($workLimitTone)
        <div class="approval-callout" x-data="{ open: true }" x-show="open">
            <flux:callout :color="$workLimitTone === 'over' ? 'red' : 'amber'" icon="plane-landing"
                :heading="($workLimitTone === 'over' ? 'Past the 13-year limit on ' : 'Reaches the 13-year limit on ').$workLimit->format('d M Y')"
                :text="$workLimitTone === 'over'
                    ? 'Foreign workers may work in Malaysia for 13 years from their entry date. This worker can only be returned to CLAB: no transfer to a contractor and no new contract.'
                    : 'Foreign workers may work in Malaysia for 13 years from their entry date. No contract can run past this date, and the worker can only be returned to CLAB after it.'">
                <x-slot name="controls">
                    <flux:button size="sm" variant="ghost" icon="x" aria-label="Close" x-on:click="open = false" />
                </x-slot>
            </flux:callout>
        </div>
    @endif

    {{-- Tabs --}}
    <flux:tab.group class="detail-tabs">
        <flux:tabs wire:model.live="tab" scrollable>
            <flux:tab name="overview">Overview</flux:tab>
            <flux:tab name="biodata">Biodata</flux:tab>
            <flux:tab name="skill">Skill</flux:tab>
            <flux:tab name="employment">Employment</flux:tab>
            <flux:tab name="documents">Documents</flux:tab>
        </flux:tabs>

        <flux:tab.panel name="overview" class="tab-panel">
            @include('livewire.labour.worker-tabs.overview')
        </flux:tab.panel>

        <flux:tab.panel name="biodata" class="tab-panel">
            @include('livewire.labour.worker-tabs.biodata')
        </flux:tab.panel>

        <flux:tab.panel name="skill" class="tab-panel">
            @include('livewire.labour.worker-tabs.skill')
        </flux:tab.panel>

        <flux:tab.panel name="employment" class="tab-panel">
            @include('livewire.labour.worker-tabs.employment')
        </flux:tab.panel>

        <flux:tab.panel name="documents" class="tab-panel">
            @include('livewire.labour.worker-tabs.documents')
        </flux:tab.panel>
    </flux:tab.group>

    @can('staff')
        {{-- Edit one section of the worker's details (opened by a card's Edit button) --}}
        @php $labels = \App\Livewire\Labour\WorkerDetails::LABELS; @endphp
        <flux:modal name="edit-details" class="w-full max-w-2xl">
            @if ($section)
                <form wire:submit="save" class="modal-form">
                    <div>
                        <flux:heading size="lg">Edit {{ strtolower(\App\Livewire\Labour\WorkerDetails::SECTIONS[$section]['title']) }}</flux:heading>
                        <flux:text class="card-header-text">
                            {{ $worker->name }} · {{ $worker->passport_no }}.
                            @if ($section === 'passport')
                                A new passport no. moves the current one to Old passport no.
                            @elseif ($section === 'employment')
                                The employer changes only by local transfer.
                            @endif
                        </flux:text>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">
                        @switch($section)
                            @case('personal')
                                <div class="sm:col-span-2">
                                    <flux:input wire:model="form.name" :label="$labels['name']" />
                                </div>
                                <flux:select wire:model="form.gender" variant="listbox" :label="$labels['gender']" placeholder="Choose">
                                    @foreach (\App\Models\Worker::GENDERS as $key => $label)
                                        <flux:select.option :value="$key">{{ $label }}</flux:select.option>
                                    @endforeach
                                </flux:select>
                                <flux:date-picker wire:model="form.date_of_birth" :label="$labels['date_of_birth']" :max="today()->subYears(18)->toDateString()" selectable-header />
                                <flux:input wire:model="form.place_of_birth" :label="$labels['place_of_birth']" />
                                <flux:select wire:model="form.nationality" variant="listbox" searchable :label="$labels['nationality']" placeholder="Choose">
                                    @foreach (\App\Models\Worker::NATIONALITIES as $country)
                                        <flux:select.option :value="$country">{{ $country }}</flux:select.option>
                                    @endforeach
                                </flux:select>
                                <flux:input wire:model="form.phone" :label="$labels['phone']" placeholder="e.g. 011-15378574" />
                                <div></div>
                                <div class="sm:col-span-2">
                                    <flux:input wire:model="form.address_line1" :label="$labels['address_line1']" />
                                </div>
                                <flux:input wire:model="form.address_line2" :label="$labels['address_line2']" />
                                <flux:input wire:model="form.address_line3" :label="$labels['address_line3']" placeholder="Town" />
                                <flux:input wire:model="form.postcode" :label="$labels['postcode']" maxlength="5" />
                                <flux:select wire:model="form.state" variant="listbox" :label="$labels['state']" placeholder="Choose" clearable>
                                    @foreach (\App\Models\Worker::STATES as $state)
                                        <flux:select.option :value="$state">{{ $state }}</flux:select.option>
                                    @endforeach
                                </flux:select>
                                <div class="sm:col-span-2">
                                    <flux:input wire:model="form.home_address" :label="$labels['home_address']" description:trailing="In the worker's own country." />
                                </div>
                                @break

                            @case('passport')
                                <flux:input wire:model="form.passport_no" :label="$labels['passport_no']" />
                                <flux:input wire:model="form.old_passport_no" :label="$labels['old_passport_no']" />
                                <flux:input wire:model="form.passport_issue_place" :label="$labels['passport_issue_place']" />
                                <flux:date-picker wire:model="form.passport_expires_at" :label="$labels['passport_expires_at']" selectable-header />
                                <flux:input wire:model="form.permit_no" :label="$labels['permit_no']" placeholder="e.g. EP900516228180525F09" />
                                <flux:date-picker wire:model="form.permit_expires_at" :label="$labels['permit_expires_at']" selectable-header clearable />
                                <flux:date-picker wire:model="form.entered_at" :label="$labels['entered_at']" :max="today()->toDateString()" selectable-header clearable />
                                @break

                            @case('kin')
                                <div class="sm:col-span-2">
                                    <flux:input wire:model="form.next_of_kin_name" :label="$labels['next_of_kin_name']" />
                                </div>
                                <flux:input wire:model="form.next_of_kin_relationship" :label="$labels['next_of_kin_relationship']" placeholder="e.g. Father" />
                                <flux:input wire:model="form.next_of_kin_phone" :label="$labels['next_of_kin_phone']" placeholder="With country code" />
                                @break

                            @case('bank')
                                <flux:input wire:model="form.bank_name" :label="$labels['bank_name']" placeholder="e.g. Maybank" />
                                <flux:input wire:model="form.bank_account_no" :label="$labels['bank_account_no']" />
                                <flux:input wire:model="form.bank_draft_no" :label="$labels['bank_draft_no']" />
                                <flux:input wire:model="form.socso_no" :label="$labels['socso_no']" />
                                <flux:input wire:model="form.kwsp_no" :label="$labels['kwsp_no']" />
                                @break

                            @case('skill')
                                <div class="sm:col-span-2">
                                    <flux:select wire:model="form.work_trade" variant="listbox" searchable :label="$labels['work_trade']" placeholder="Choose a trade" clearable>
                                        @foreach (\App\Models\Worker::WORK_TRADES as $code => $trade)
                                            <flux:select.option :value="$code">{{ $code }} – {{ $trade }}</flux:select.option>
                                        @endforeach
                                    </flux:select>
                                </div>
                                <flux:date-picker wire:model="form.scc_accredited_at" :label="$labels['scc_accredited_at']" :max="today()->toDateString()" selectable-header clearable />
                                <flux:input wire:model="form.scc_ref_no" :label="$labels['scc_ref_no']" placeholder="Blank if not accredited" />
                                @break

                            @case('green_card')
                                <flux:input wire:model="form.green_card_no" :label="$labels['green_card_no']" placeholder="Blank if not registered" />
                                <flux:date-picker wire:model="form.green_card_expires_at" :label="$labels['green_card_expires_at']" selectable-header clearable />
                                <div class="sm:col-span-2">
                                    <flux:switch wire:model="form.biometric_registered" :label="$labels['biometric_registered']" align="left" />
                                </div>
                                @break

                            @case('employment')
                                <flux:select wire:model="form.type" variant="listbox" :label="$labels['type']">
                                    @foreach (\App\Models\Worker::TYPES as $key => $label)
                                        <flux:select.option :value="$key">{{ $label }}</flux:select.option>
                                    @endforeach
                                </flux:select>
                                <flux:date-picker wire:model="form.contract_expires_at" :label="$labels['contract_expires_at']" selectable-header clearable />
                                <flux:input wire:model="form.salary" type="number" step="0.01" min="0" :label="$labels['salary']" />
                                <flux:select wire:model="form.recruiter_id" variant="listbox" searchable :label="$labels['recruiter_id']" placeholder="Choose a recruiter" clearable>
                                    @foreach ($this->recruiterOptions() as $recruiter)
                                        <flux:select.option :value="(string) $recruiter->id" wire:key="recruiter-{{ $recruiter->id }}">{{ $recruiter->optionLabel() }}</flux:select.option>
                                    @endforeach
                                </flux:select>
                                <flux:input wire:model="form.person_in_charge" :label="$labels['person_in_charge']" />
                                <div></div>
                                <flux:switch wire:model.live="form.jtk_submitted" :label="$labels['jtk_submitted']" align="left" />
                                @if ($form['jtk_submitted'] ?? false)
                                    <flux:input wire:model="form.jtk_reference_no" :label="$labels['jtk_reference_no']" placeholder="e.g. JTK/60K/2023/01234" />
                                @endif
                                @break
                        @endswitch
                    </div>

                    <div class="modal-actions">
                        <flux:modal.close>
                            <flux:button variant="ghost">Cancel</flux:button>
                        </flux:modal.close>
                        <flux:button type="submit" variant="primary">Save changes</flux:button>
                    </div>
                </form>
            @endif
        </flux:modal>
    @endcan

    {{-- Photo, larger: opened by clicking the photo in the header --}}
    @if ($worker->photo)
        <flux:modal name="photo-view">
            <div class="modal-form w-80 sm:w-96">
                <div>
                    <flux:heading size="lg">Photo</flux:heading>
                    <flux:text class="card-header-text">{{ $worker->name }} · {{ $worker->passport_no }}</flux:text>
                </div>

                <img src="{{ $worker->photoUrl() }}" alt="Photo of {{ $worker->name }}" class="max-h-[65vh] w-full rounded-lg bg-zinc-100 object-contain dark:bg-zinc-800">

                <flux:text size="sm">{{ $worker->photo->file_name }}, uploaded {{ $worker->photo->uploaded_at->format('d M Y') }}.</flux:text>
            </div>
        </flux:modal>
    @endif

    {{-- Photo: add or change it --}}
    <flux:modal name="worker-photo" class="save-view-modal">
        <div class="modal-form">
            <div>
                <flux:heading size="lg">Photo</flux:heading>
                <flux:text class="card-header-text">
                    Passport-style photo of {{ $worker->name }}, taken with each permit renewal.
                    @can('staff')
                        JPG, PNG or WEBP, up to 2 MB. A new photo becomes the current one; earlier photos stay in Documents.
                    @endcan
                </flux:text>
            </div>

            <div class="flex justify-center">
                <flux:avatar size="xl" :src="$worker->photoUrl()" :name="$worker->name" :initials="$worker->initials()" />
            </div>

            <flux:error name="photo" />

            @if ($worker->photo)
                <div class="text-center">
                    <flux:text size="sm">Current: {{ $worker->photo->file_name }}, uploaded {{ $worker->photo->uploaded_at->format('d M Y') }}.</flux:text>
                </div>
            @endif

            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="ghost">Close</flux:button>
                </flux:modal.close>

                @can('staff')
                    <flux:file-upload wire:model="photo" accept="image/png,image/jpeg,image/webp">
                        <flux:button variant="primary" icon="image-up">
                            <span wire:loading.remove wire:target="photo">{{ $worker->photo ? 'Upload new photo' : 'Upload photo' }}</span>
                            <span wire:loading wire:target="photo">Uploading…</span>
                        </flux:button>
                    </flux:file-upload>
                @endcan
            </div>
        </div>
    </flux:modal>
</div>
