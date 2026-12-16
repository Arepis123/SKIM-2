{{-- "Forgot password?" from the sign-in page: the email gets a link to set a new password (SetPasswordLink) --}}
<div>
    <div class="auth-title">
        <img src="{{ asset('images/clab-icon.png') }}" alt="CLAB" class="auth-icon">
        <flux:heading size="xl" level="1">Forgot password</flux:heading>
        <flux:text>We'll email you a link to set a new one.</flux:text>
    </div>

    @if ($sent)
        <div class="stack">
            <flux:callout color="green" icon="envelope" heading="Check your email"
                :text="'If '.$email.' has a SKIM account, a link to set a new password is on its way. It can take a few minutes.'" />

            <flux:button :href="route('login')" variant="primary" class="full-width">Back to sign in</flux:button>
        </div>
    @else
        <form wire:submit="send" class="stack">
            <flux:input wire:model="email" label="Email" type="email" placeholder="The email you sign in with" autocomplete="email" autofocus />

            <flux:button type="submit" variant="primary" class="full-width">Email me a link</flux:button>

            <div class="auth-back">
                <flux:link :href="route('login')" variant="subtle" class="text-sm">Back to sign in</flux:link>
            </div>
        </form>
    @endif
</div>
