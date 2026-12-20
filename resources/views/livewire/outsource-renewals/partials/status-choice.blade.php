{{-- A worker leaving an outsource renewal: their substatus and status from now, seeing the permit and passport dates --}}
@php $statusGroups = \App\Support\OptionLists::groups('substatuses'); @endphp
<div class="grid grid-cols-2 gap-4">
    <div>
        <flux:text>Permit expiry</flux:text>
        <x-expiry-date :date="$worker->permit_expires_at" field />
    </div>
    <div>
        <flux:text>Passport expiry</flux:text>
        <x-expiry-date :date="$worker->passportExpiry()" field />
    </div>
</div>

<flux:select wire:model.live="substatusAfter" variant="listbox" searchable label="Substatus from now" placeholder="Choose a substatus"
    :description="$worker->substatus_before ? 'Before the renewal: '.\App\Models\Worker::STATUSES[$worker->status_before]['label'].' · '.$worker->substatus_before.'.' : null">
    @foreach ($worker->substatusChoices() as $option)
        <flux:select.option :value="$option">{{ $option }} ({{ \App\Models\Worker::STATUSES[$statusGroups[$option] ?? 'active']['label'] }})</flux:select.option>
    @endforeach
</flux:select>

<flux:select wire:model="statusAfter" label="Status from now" description="Follows the substatus. Change it if needed.">
    @foreach (\App\Models\Worker::STATUSES as $key => $status)
        <flux:select.option :value="$key">{{ $status['label'] }}</flux:select.option>
    @endforeach
</flux:select>
