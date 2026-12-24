{{-- The days away, who stands in and why (App\Livewire\Concerns\SetsStandIns): Settings > Away and Configuration > Stand-Ins --}}
@php $standIns = $this->standIns; @endphp
<div class="stack">
    <flux:date-picker wire:model.live="dates" mode="range" label="First and last day" placeholder="Pick the days" clearable
        :min="today()->toDateString()" :max-range="\App\Models\ApprovalDelegation::MAX_DAYS + 1"
        :description:trailing="'Both days included, at most '.\App\Models\ApprovalDelegation::MAX_DAYS.' days apart.'" />

    <flux:select wire:model="standIn" label="Stand-in" :placeholder="$standIns->isEmpty() ? 'No one can stand in' : 'Pick who stands in'" :disabled="$standIns->isEmpty()"
        :description:trailing="$this->standInRule()">
        @foreach ($standIns as $user)
            <flux:select.option :value="$user->id" wire:key="stand-in-{{ $user->id }}">{{ $user->name }}</flux:select.option>
        @endforeach
    </flux:select>

    <flux:input wire:model="reason" label="Reason" placeholder="e.g. Annual leave" maxlength="255" />
</div>
