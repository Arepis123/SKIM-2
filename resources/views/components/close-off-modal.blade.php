{{--
    "What to undo": closing off an application rejected in approval (Livewire\Concerns\ClosesOffRejection).
    <x-close-off-modal :record="$batch" what="batch" />
--}}
@props(['record', 'what'])

<flux:modal name="close-off" class="w-full max-w-lg">
    @if ($record->canCloseOff(auth()->user()))
        @php
            $choices = $record->undoChoices();
            $notes = $record->undoNotes();
        @endphp
        <form wire:submit="closeOffRejection" class="modal-form">
            <div>
                <flux:heading size="lg">Close off {{ $record->doneName() }}?</flux:heading>
                <flux:text class="card-header-text">
                    It was rejected in approval, so it ends here.
                    {{ $choices ? 'Tick what to undo.' : 'There is nothing to undo.' }}
                    The {{ $what }} is then marked as done.
                </flux:text>
            </div>

            @if ($choices || $notes)
                <div class="stack">
                    @if ($choices)
                        <flux:checkbox.group wire:model="undo">
                            @foreach ($choices as $key => $choice)
                                <flux:checkbox :value="$key" :label="$choice['label']" :description="$choice['text'].' If unticked: '.lcfirst($choice['otherwise'])" />
                            @endforeach
                        </flux:checkbox.group>
                    @endif
                    @foreach (array_filter(array_column($choices, 'warning')) as $warning)
                        <flux:callout color="amber" icon="triangle-exclamation-point" :text="$warning" />
                    @endforeach
                    @foreach ($notes as $note)
                        <flux:text size="sm">{{ $note }}</flux:text>
                    @endforeach
                </div>
            @endif

            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="filled">Cancel</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary">Close off</flux:button>
            </div>
        </form>
    @endif
</flux:modal>
