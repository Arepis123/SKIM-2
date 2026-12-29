{{-- Why a worker has a new passport, bound to $model: suggestions from Configuration > Passport Change Reasons, or typed --}}
<flux:autocomplete wire:model="{{ $model }}" placeholder="Choose or type a reason">
    @foreach (\App\Support\OptionLists::values('passport-change-reasons') as $option)
        <flux:autocomplete.item>{{ $option }}</flux:autocomplete.item>
    @endforeach
</flux:autocomplete>
