{{-- Configuration > Sign-in page > Two-step sign-in: an emailed code after the password, on a browser SKIM doesn't trust yet --}}
<div class="config-section">
    <div>
        <flux:heading size="lg">Two-step sign-in</flux:heading>
        <flux:text>A password alone can be guessed or shared. With two-step sign-in, someone signing in on a browser SKIM doesn't know is also asked for a code emailed to them.</flux:text>
    </div>

    <flux:card class="stack">
        <flux:switch
            wire:model.live="enabled"
            label="Ask for an emailed code"
            description="After the password, a 6-digit code goes to the user's email; it works for {{ \App\Livewire\Auth\Login::CODE_MINUTES }} minutes. If they tick &quot;Trust this browser&quot;, that browser asks again after {{ \App\Models\TrustedBrowser::DAYS }} days. Before it goes on, SKIM emails you to make sure the codes can be sent."
        />

        @if ($enabled)
            <flux:text size="sm">{{ $this->trustedBrowsers }} {{ str('browser')->plural($this->trustedBrowsers) }} trusted now. "Sign out everywhere" on a user's page makes theirs ask again.</flux:text>
        @endif
    </flux:card>

    <flux:callout icon="information-circle" color="zinc" heading="If SKIM's email stops working">
        <flux:callout.text>
            While this is on, no one can sign in on a new browser without their code. Anyone still signed in, or on a trusted browser, can turn it off here. Otherwise, whoever looks after SKIM's server can turn it off with <code>php artisan skim:two-step off</code>.
        </flux:callout.text>
    </flux:callout>
</div>
