<div>
    <div class="auth-title">
        <img src="{{ asset('images/clab-icon.png') }}" alt="CLAB" class="auth-icon">
        <flux:heading size="xl" level="1">Sistem SKIM</flux:heading>
        <flux:text>Construction Labour Exchange Centre Berhad</flux:text>
    </div>

    @if (session('status'))
        <flux:callout color="amber" icon="triangle-exclamation-point" :text="session('status')" class="auth-status" />
    @endif

    @if ($pending = $this->pending)
        {{-- Two-step sign-in: the code emailed for a browser SKIM doesn't trust yet --}}
        <form wire:submit="verify" class="stack" wire:key="code-step">
            <div class="auth-code-intro">
                <flux:heading size="lg">Check your email</flux:heading>
                <flux:text>We've emailed a 6-digit code to <strong>{{ $pending['email'] }}</strong>. It works for {{ \App\Livewire\Auth\Login::CODE_MINUTES }} minutes.</flux:text>
            </div>

            <div x-init="$nextTick(() => $el.querySelector('input')?.focus())">
                <flux:otp wire:model="code" length="6" submit="auto" aria-label="Sign-in code" class="auth-code" />
                <flux:error name="code" class="auth-code-error" />
            </div>

            @if ($notice)
                <flux:text size="sm" class="auth-notice">{{ $notice }}</flux:text>
            @endif

            <flux:checkbox wire:model="trustBrowser" label="Trust this browser for {{ \App\Models\TrustedBrowser::DAYS }} days"
                description="No code here until then. Leave it unticked on a shared or public computer." />

            <flux:button type="submit" variant="primary" class="full-width">Sign in</flux:button>

            <div class="auth-code-links">
                <flux:link as="button" wire:click="resend" variant="subtle" class="text-sm">Send another code</flux:link>
                <flux:link as="button" wire:click="startOver" variant="subtle" class="text-sm">Use another account</flux:link>
            </div>
        </form>
    @else
        <form wire:submit="login" class="stack" wire:key="password-step">
            @if ($signedInAs)
                {{-- A second account on this browser (App\Support\SignedInAccounts) --}}
                <div class="auth-code-intro">
                    <flux:heading size="lg">Sign in to another account</flux:heading>
                    <flux:text>You stay signed in as <strong>{{ $signedInAs }}</strong>. Switch between the two from your name at the top.</flux:text>
                </div>
            @endif

            <flux:input wire:model="email" label="Email" type="email" placeholder="Enter your email" autocomplete="email" autofocus />

            <flux:input wire:model="password" label="Password" type="password" placeholder="Enter your password" autocomplete="current-password" viewable />

            <div class="auth-remember">
                <flux:checkbox wire:model="remember" label="Remember me for 7 days" />
                @unless ($signedInAs)
                    <flux:link :href="route('password.request')" variant="subtle" class="text-sm">Forgot password?</flux:link>
                @endunless
            </div>

            <flux:button type="submit" variant="primary" class="full-width">Sign in</flux:button>
            @if ($signedInAs)
                <flux:button :href="route(auth()->user()?->homeRoute() ?? 'login')" variant="filled" class="full-width">Cancel</flux:button>
            @endif
        </form>
    @endif
</div>
