{{-- Leave without saving? Asked on an edit page (ConfirmsChanges) when the form ($wire.form) differs from the record
     ($saved, in the same shape), on leaving by a link or a page sent from the server, and by Back or Forward
     (Livewire's livewire:navigate, stopped), or by closing or reloading the tab (the browser's own question).
     Spaces around a value don't count, a switch never set counts as off, the order of a list of codes doesn't count,
     and a row added but left blank (no id, nothing filled in) doesn't count.
     Back and Forward have already moved the address when Livewire asks, so it's moved back to this page (Livewire asks
     again for that, and is stopped again); the history entry's index (the browser's Navigation API) tells which way,
     and without it Back is assumed. Open dialogs are closed as the page is left, so the copy Livewire keeps for Back
     has none open. On window, listeners run in the order added (even with capture), so popstate can't be caught first.
     what: whose changes, e.g. "this worker". --}}
@props(['saved' => [], 'what' => 'this record'])

<div
    x-data="{
        saved: @js($saved),
        here: location.href,
        index: window.navigation?.currentEntry?.index,
        leaving: false,
        restoring: false,
        to: null,
        steps: 0,
        changed() {
            let value = (v) => {
                if (Array.isArray(v)) {
                    let items = v.map(value).filter((item) => ! (item && typeof item === 'object' && ! item.id && Object.entries(item).every(([field, x]) => field === 'key' || x === '')))

                    return items.every((item) => typeof item === 'string') ? items.sort() : items
                }
                if (v && typeof v === 'object') {
                    return Object.fromEntries(Object.keys(v).sort().map((field) => [field, value(v[field])]))
                }

                return v === true ? '1' : (v === false || v === null || v === undefined ? '' : String(v).trim())
            }

            return ! this.$wire.done && JSON.stringify(value(this.$wire.form)) !== JSON.stringify(value(this.saved))
        },
        guard(event) {
            if (this.restoring && event.detail.history) {
                event.preventDefault()

                return
            }
            if (this.leaving || ! this.changed()) {
                return
            }

            event.preventDefault()
            this.to = event.detail.url.toString()
            this.steps = 0
            if (event.detail.history) {
                let index = window.navigation?.currentEntry?.index
                this.steps = (this.index !== undefined && index !== undefined ? index - this.index : 0) || -1
                this.restoring = true
                history.go(-this.steps)
            }
            this.$flux.modal('leave-without-saving').show()
        },
        leave() {
            this.leaving = true
            this.steps ? history.go(this.steps) : Livewire.navigate(this.to)
        },
    }"
    x-on:livewire:navigate.document="guard($event)"
    x-on:popstate.window="if (location.href === here) restoring = false"
    x-on:livewire:navigating.document="document.querySelectorAll('dialog[open]').forEach((dialog) => dialog.close())"
    x-on:beforeunload.window="if (! leaving && changed()) { $event.preventDefault(); $event.returnValue = '' }"
>
    <flux:modal name="leave-without-saving" class="save-view-modal">
        <div class="modal-form">
            <div>
                <flux:heading size="lg">Leave without saving?</flux:heading>
                <flux:text class="card-header-text">Your changes to {{ $what }} haven't been saved. If you leave now, they're lost.</flux:text>
            </div>
            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="filled">Keep editing</flux:button>
                </flux:modal.close>
                <flux:button variant="danger" x-on:click="leave()">Leave without saving</flux:button>
            </div>
        </div>
    </flux:modal>
</div>
