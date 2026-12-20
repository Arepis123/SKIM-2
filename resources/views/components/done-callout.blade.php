{{--
    On an application's page (VDR batch, PLKS renewal, local transfer): ticked as done for audit when it ended, with a
    Super Admin's "Undo done", or, once a Super Admin undid it, the nudge to mark it done again (CanBeMarkedDone,
    MarksDone). Needs doneMarks loaded. In a callout-stack, done comes after those to act on (is-info); marking it again doesn't.
    <x-done-callout :record="$batch" what="batch" />
--}}
@props(['record', 'what'])

@php $last = $record->doneMarks->first(); @endphp

@if ($record->isDone())
    <div class="approval-callout is-info">
        <flux:callout color="green" icon="lock" :heading="'Done: ticked by '.$record->done_by.' on '.$record->done_at->format('d M Y, g:i a')"
            :text="($record->done_note ? 'Remark: '.$record->done_note.' ' : '').'Locked for audit: the '.$what.' can no longer be changed.'" inline>
            @if ($record->canUndoDone(auth()->user()))
                <x-slot name="actions">
                    <flux:button size="sm" wire:click="startUndoDone">Undo done</flux:button>
                </x-slot>
            @endif
        </flux:callout>
    </div>
@elseif ($record->hasEnded())
    <div class="approval-callout">
        <flux:callout color="sky" icon="check-check" heading="Next: mark it as done again"
            :text="($last?->isUndo() ? 'Unlocked by '.$last->by.' on '.$last->created_at->format('d M Y').'. Reason: '.$last->note.' ' : '').'Once it is put right, mark the '.$what.' as done to lock it for audit again.'" />
    </div>
@endif
