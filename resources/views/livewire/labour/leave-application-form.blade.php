{{-- Labour > Leave application > New application, or a draft put right, to send again --}}
<div class="list-page">
    @php
        $backUrl = route('labour.leave');
        $editing = $this->editing;
        $worker = $this->selectedWorker;
    @endphp

    <x-breadcrumbs :items="[
        ['label' => 'Labour'],
        ['label' => 'Leave Application', 'href' => $backUrl],
        ['label' => $editing ? 'Edit '.$editing->reference_no : 'New Application'],
    ]" />

    <div>
        <flux:heading size="xl" level="1">{{ $editing ? 'Edit Leave Application '.$editing->reference_no : 'New Leave Application' }}</flux:heading>
        <flux:subheading>
            For a worker returning to their home country. Leave is up to {{ \App\Models\LeaveApplication::MAX_DAYS }} days, and the work permit and passport must stay valid until the return date.
            {{ $editing ? 'Put it right, then send it for approval again. It starts again from the first step.' : 'Once it is approved, staff print CLAB\'s letter for Immigration.' }}
        </flux:subheading>
    </div>

    @if ($editing)
        <x-approval-callout :request="$editing->approvalRequest" />
    @endif

    <form wire:submit="submit" class="application-form">
        <flux:card size="sm">
            <flux:heading>Worker</flux:heading>
            <div class="form-grid card-form">
                <flux:field class="span-2">
                    <flux:select wire:model.live="workerId" variant="combobox" :filter="false" placeholder="Search name, passport or permit no." aria-label="Worker">
                        <x-slot name="input">
                            <flux:select.input wire:model.live.debounce.300ms="workerQuery" />
                        </x-slot>

                        @foreach ($this->workerOptions as $option)
                            <flux:select.option :value="$option->id" wire:key="wo-{{ $option->id }}">
                                {{ $option->name }} · {{ $option->passport_no }} · {{ $option->contractor->name }}
                            </flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:error name="workerId" />
                </flux:field>
            </div>

            @if ($worker)
                <div>
                    <div>
                        <flux:text>Contractor</flux:text>
                        <flux:heading>{{ $worker->contractor->name }}</flux:heading>
                    </div>
                    <div>
                        <flux:text>Nationality</flux:text>
                        <flux:heading>{{ $worker->nationality }}</flux:heading>
                    </div>
                    <div>
                        <flux:text>Status</flux:text>
                        <flux:heading>{{ $worker->statusLabel() }} · {{ $worker->substatusLabel() }}</flux:heading>
                    </div>
                    <div>
                        <flux:text>Permit no.</flux:text>
                        <flux:heading>{{ $worker->permit_no ?? '—' }}</flux:heading>
                    </div>
                    <div>
                        <flux:text>Permit expiry</flux:text>
                        <x-expiry-date :date="$worker->permit_expires_at" field />
                    </div>
                    <div>
                        <flux:text>Passport expiry</flux:text>
                        <x-expiry-date :date="$worker->passport_expires_at" field />
                    </div>
                </div>
            @endif
        </flux:card>

        <flux:card size="sm">
            <flux:heading>Leave</flux:heading>
            <div class="form-grid card-form">
                <flux:select wire:model="leaveReason" variant="listbox" label="Reason" placeholder="Choose a reason">
                    @foreach (\App\Support\OptionLists::values('leave-reasons', $editing?->reason) as $option)
                        <flux:select.option :value="$option">{{ $option }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:field class="span-2">
                    <flux:label>Destination</flux:label>
                    <flux:input wire:model="destination" placeholder="e.g. Surabaya, Indonesia" />
                    <flux:error name="destination" />
                </flux:field>

                <flux:date-picker wire:model.live="leaveFrom" label="Leave from" :min="today()->toDateString()" />

                <flux:date-picker wire:model.live="returnBy" label="Return by" :min="$leaveFrom ?: today()->toDateString()" />
            </div>

            @if ($problem = $this->leaveProblem)
                <flux:callout variant="danger" icon="circle-exclamation-point" :heading="$problem" class="card-form" />
            @elseif ($worker && $leaveFrom && $returnBy)
                <flux:callout variant="success" icon="check" :heading="'Eligible: '.(\Illuminate\Support\Carbon::parse($leaveFrom)->diffInDays(\Illuminate\Support\Carbon::parse($returnBy)) + 1).' days of leave.'" class="card-form" />
            @endif
        </flux:card>

        <flux:card size="sm">
            <flux:heading>Travel</flux:heading>
            <flux:text class="card-header-text">How the worker leaves Malaysia. Any terminal may be used.</flux:text>
            <div class="form-grid card-form">
                <flux:select wire:model.live="transport" variant="listbox" label="Transportation" placeholder="Choose transportation">
                    @foreach (\App\Models\LeaveApplication::TRANSPORTS as $key => $meta)
                        <flux:select.option :value="$key">{{ $meta['label'] }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:field class="span-2">
                    <flux:label>Exit terminal</flux:label>
                    <flux:select wire:model="exitPoint" wire:key="exit-{{ $transport ?: 'none' }}" variant="listbox" :placeholder="$transport ? 'Choose a terminal' : 'Choose transportation first'" :disabled="! $transport">
                        @foreach (\App\Models\LeaveApplication::TRANSPORTS[$transport]['exit_points'] ?? [] as $point)
                            <flux:select.option :value="$point">{{ $point }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:error name="exitPoint" />
                </flux:field>

                <flux:field class="span-2">
                    <flux:label badge="Optional">Attachment</flux:label>
                    <flux:description>Flight ticket or other supporting document.</flux:description>

                    @if ($attachment)
                        <flux:file-item :heading="$attachment->getClientOriginalName()" :size="$attachment->getSize()">
                            <x-slot name="actions">
                                <flux:file-item.remove wire:click="$set('attachment', null)" />
                            </x-slot>
                        </flux:file-item>
                    @elseif ($editing?->attachment_path && ! $removeAttachment)
                        <flux:file-item :heading="$editing->attachment_name" icon="paperclip">
                            <x-slot name="actions">
                                <flux:file-item.remove wire:click="$set('removeAttachment', true)" />
                            </x-slot>
                        </flux:file-item>
                    @else
                        <flux:file-upload wire:model="attachment" accept=".pdf,.jpg,.jpeg,.png">
                            <flux:file-upload.dropzone heading="Drop the file or click to browse" text="PDF, JPG or PNG, up to 5 MB" inline with-progress />
                        </flux:file-upload>
                    @endif

                    <flux:error name="attachment" />
                </flux:field>
            </div>
        </flux:card>

        <div class="settings-actions">
            <flux:button variant="filled" :href="$backUrl" wire:navigate>Cancel</flux:button>
            <flux:button type="submit" variant="primary">{{ $editing ? 'Send for approval' : 'Submit application' }}</flux:button>
        </div>
    </form>
</div>
