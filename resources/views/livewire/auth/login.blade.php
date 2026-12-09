<div>
    <flux:card>
        <form wire:submit="login" class="stack">
            <img src="{{ asset('images/clab-logo.png') }}" alt="CLAB — Construction Labour Exchange Centre Berhad" class="auth-logo">

            <div>
                <flux:heading size="lg">Sign in to your account</flux:heading>
                <flux:text>Welcome back! Enter your details below.</flux:text>
            </div>

            <flux:input wire:model="email" label="Email" type="email" placeholder="you@example.com" autocomplete="email" autofocus />

            <flux:field>
                <div class="mb-3 flex justify-between">
                    <flux:label>Password</flux:label>
                    <flux:link href="#" variant="subtle" class="text-sm">Forgot password?</flux:link>
                </div>
                <flux:input wire:model="password" type="password" placeholder="Your password" autocomplete="current-password" viewable />
                <flux:error name="password" />
            </flux:field>

            <flux:checkbox wire:model="remember" label="Remember me for 30 days" />

            <flux:button type="submit" variant="primary" class="full-width">Sign in</flux:button>
        </form>
    </flux:card>
</div>
