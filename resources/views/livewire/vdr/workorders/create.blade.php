{{-- VDR > New workorder: the contractor and the type of workers, then the government's quota approval --}}
<div class="list-page">
    @php $backUrl = route('vdr.workorders.index'); @endphp

    <x-breadcrumbs :items="[
        ['label' => 'VDR'],
        ['label' => 'All VDRs', 'href' => $backUrl],
        ['label' => 'New workorder'],
    ]" />

    <div>
        <flux:heading size="xl" level="1">New workorder</flux:heading>
        <flux:subheading>Open a contractor's file for new foreign workers. Its batches can't apply for more workers than the quota approves.</flux:subheading>
    </div>

    <form wire:submit="submit" class="application-form">
        <flux:card size="sm">
            <flux:heading>Workorder</flux:heading>
            <div class="form-grid card-form">
                <flux:select wire:model.live="contractorId" variant="combobox" :filter="false" label="Contractor" description:trailing="Only active contractors can bring in workers." placeholder="Search name or CLAB ID" class="span-2">
                    <x-slot name="input">
                        <flux:select.input wire:model.live.debounce.300ms="contractorSearch" />
                    </x-slot>

                    @foreach ($this->contractorOptions as $option)
                        <flux:select.option :value="(string) $option->id" wire:key="contractor-{{ $option->id }}">{{ $option->name }} · {{ $option->clab_id }}</flux:select.option>
                    @endforeach
                </flux:select>

                {{-- Required: a workorder is for Normal or Outsource workers, never both --}}
                <flux:field class="span-2">
                    <flux:label>Worker type</flux:label>
                    <flux:radio.group wire:model.live="workerType" variant="cards" class="flex-wrap">
                        @foreach (\App\Models\Worker::TYPES as $key => $label)
                            <flux:radio :value="$key" :label="$label" :description="\App\Models\VdrWorkorder::WORKER_TYPE_NOTES[$key]" />
                        @endforeach
                    </flux:radio.group>
                    <flux:description>Every batch under the workorder is of this type. For the other type, open another workorder.</flux:description>
                    <flux:error name="workerType" />
                </flux:field>

                <flux:date-picker wire:model="submittedAt" label="Date submitted" :max="today()->toDateString()" />

                <flux:input wire:model="ackNo" label="Acknowledgement no." badge="Optional" placeholder="e.g. AK/26/01234" />
            </div>

            @if ($contractor = $this->contractor)
                <div class="card-form">
                    <div>
                        <div>
                            <flux:text>CLAB ID</flux:text>
                            <flux:heading>{{ $contractor->clab_id }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>CIDB grade</flux:text>
                            <flux:heading>{{ $contractor->cidb_grade }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>Person in charge</flux:text>
                            <flux:heading>{{ $contractor->pic_name }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>Phone</flux:text>
                            <flux:heading>{{ $contractor->phone }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>Email</flux:text>
                            <flux:heading>{{ $contractor->email ?? '—' }}</flux:heading>
                        </div>
                    </div>
                </div>

                @foreach ($this->openWorkorders as $open)
                    <div class="approval-callout" wire:key="open-{{ $open->id }}">
                        <flux:callout icon="ticket" color="sky"
                            :heading="$contractor->name.' already has '.mb_strtolower($open->workerTypeLabel()).' workorder '.$open->workorder_no.' with '.$open->quotaLeft().' '.str('place')->plural($open->quotaLeft()).' left'"
                            :text="'Its quota is valid until '.$open->quota->expires_at->format('d M Y').'. Register a batch there unless this is a new quota approval.'" inline>
                            <x-slot name="actions">
                                <flux:button size="sm" :href="route('vdr.workorders.show', $open)" wire:navigate>Open {{ $open->workorder_no }}</flux:button>
                            </x-slot>
                        </flux:callout>
                    </div>
                @endforeach
            @endif
        </flux:card>

        <flux:card size="sm">
            <flux:heading>Quota approval</flux:heading>
            <flux:text class="card-header-text">From the government's approval letter: how many workers the contractor may bring in, and until when.</flux:text>
            <div class="form-grid card-form">
                <flux:input wire:model="approvalNo" label="Approval no." placeholder="e.g. KDN.IM.S.600-2/2/3 Jld.2(15)" class="span-2" />

                <flux:input wire:model="approvedCount" type="number" min="1" label="Workers approved" placeholder="e.g. 10" />

                <flux:date-picker wire:model.live="approvedAt" label="Approval date" :max="today()->toDateString()" />

                <flux:date-picker wire:model="expiresAt" label="Expiry date" description:trailing="A year after the approval date, unless the letter says otherwise." />
            </div>
        </flux:card>

        <div class="settings-actions">
            <flux:button variant="filled" :href="$backUrl" wire:navigate>Cancel</flux:button>
            <flux:button type="submit" variant="primary">Create workorder</flux:button>
        </div>
    </form>
</div>
