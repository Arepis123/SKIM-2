{{-- Sign out everywhere (SignsUsersOut): on Super Admin > Users and a user's page --}}
<flux:modal name="sign-out-user" class="save-view-modal">
    @if ($signingOut = $this->signingOut)
        <form wire:submit="signOutEverywhere" class="modal-form">
            <div>
                <flux:heading size="lg">Sign {{ $signingOut->name }} out everywhere?</flux:heading>
                <flux:text class="card-header-text">
                    Every browser they're signed in on is signed out at its next click, "Remember me" ones too, and none stays trusted for two-step sign-in. For a lost phone or laptop, or a password someone else may know.
                </flux:text>
            </div>

            <flux:checkbox wire:model="newPassword" label="Also make them set a new password"
                description="Their current password stops working, and they're emailed a link to set a new one." />

            <div class="modal-actions">
                <flux:modal.close>
                    <flux:button variant="ghost">Cancel</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="danger" icon="log-out">Sign out everywhere</flux:button>
            </div>
        </form>
    @endif
</flux:modal>
