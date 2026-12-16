{{-- The emailed link's page (SetPasswordLink): choose a password, then straight in --}}
<div>
    <div class="auth-title">
        <img src="{{ asset('images/clab-icon.png') }}" alt="CLAB" class="auth-icon">
        <flux:heading size="xl" level="1">Set your password</flux:heading>
        <flux:text>For {{ $email ?: 'your SKIM account' }}</flux:text>
    </div>

    <form wire:submit="save" class="stack">
        <flux:input wire:model="password" label="New password" type="password" autocomplete="new-password" viewable autofocus
            description="At least 8 characters, with letters and numbers." />

        <flux:input wire:model="password_confirmation" label="Type it again" type="password" autocomplete="new-password" viewable />

        <flux:button type="submit" variant="primary" class="full-width">Set password and sign in</flux:button>
    </form>
</div>
