{{-- Save these changes? Every change on an edit page (ConfirmsChanges), before it's saved: a field changed by accident
     shows here, and Undo puts it back. A change that follows from another says why, in place of an Undo.
     changes: section key => ['title' => …, 'changes' => [key => ['label', 'before', 'after', 'follows']]] --}}
@props(['changes' => []])

<flux:modal name="confirm-changes" class="w-full max-w-2xl">
    <div class="modal-form">
        <div>
            <flux:heading size="lg">Save these changes?</flux:heading>
            <flux:text class="card-header-text">Check each one. Undo any you didn't mean to make.</flux:text>
        </div>

        @foreach ($changes as $sectionKey => $section)
            <div wire:key="changes-{{ $sectionKey }}">
                <flux:heading>{{ $section['title'] }}</flux:heading>
                <flux:table class="table-compact change-list">
                    <flux:table.columns>
                        <flux:table.column>Field</flux:table.column>
                        <flux:table.column>Before</flux:table.column>
                        <flux:table.column>After</flux:table.column>
                        <flux:table.column><span class="sr-only">Undo</span></flux:table.column>
                    </flux:table.columns>
                    <flux:table.rows>
                        @foreach ($section['changes'] as $key => $change)
                            <flux:table.row :key="'change-'.$key">
                                <flux:table.cell class="change-value">{{ $change['label'] }}</flux:table.cell>
                                <flux:table.cell class="change-value change-before">{{ $change['before'] ?? '–' }}</flux:table.cell>
                                <flux:table.cell class="change-value" variant="strong">
                                    {{ $change['after'] ?? '–' }}
                                    @if ($change['follows'])
                                        <span class="change-follows">{{ $change['follows'] }}</span>
                                    @endif
                                </flux:table.cell>
                                <flux:table.cell align="end">
                                    @unless ($change['follows'])
                                        <flux:button size="sm" variant="ghost" icon="undo-2" inset="top bottom" wire:click="undo('{{ $key }}')" aria-label="Undo the change to {{ $section['title'] }}: {{ $change['label'] }}">Undo</flux:button>
                                    @endunless
                                </flux:table.cell>
                            </flux:table.row>
                        @endforeach
                    </flux:table.rows>
                </flux:table>
            </div>
        @endforeach

        <div class="modal-actions">
            <flux:modal.close>
                <flux:button variant="ghost">Go back</flux:button>
            </flux:modal.close>
            <flux:button variant="primary" icon="check" wire:click="submit">Save changes</flux:button>
        </div>
    </div>
</flux:modal>
