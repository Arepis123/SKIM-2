<div class="settings-page">
    @if (auth()->user()->usesBoxMenu())
        {{-- No sidebar with the box menu: the way back to Home --}}
        <x-breadcrumbs :items="[['label' => 'Profile']]" />
    @endif

    <flux:heading size="xl" level="1">Profile</flux:heading>

    <flux:separator variant="subtle" class="settings-divider" />

    {{-- Photo --}}
    <section class="settings-section">
        <div>
            <flux:heading size="lg">Photo</flux:heading>
            <flux:subheading>This is how others will see you across SKIM.</flux:subheading>
        </div>

        <div class="settings-body">
            <div class="photo-row">
                <flux:avatar
                    circle
                    color="auto"
                    :color:seed="$user->email"
                    :src="$user->avatarUrl()"
                    :name="$user->name"
                    :initials="$user->initials()"
                    class="profile-avatar"
                />

                <div>
                    <flux:heading>Profile photo</flux:heading>
                    <flux:text>JPG, PNG or WEBP. Max 2 MB.</flux:text>
                </div>
            </div>

            <flux:error name="photo" />

            <div class="settings-actions">
                @if ($user->avatar_path)
                    <flux:button wire:click="removePhoto" wire:confirm="Remove your profile photo?" variant="filled">
                        Remove
                    </flux:button>
                @endif

                {{-- Pro: file upload, triggered by the button --}}
                <flux:file-upload wire:model="photo" accept="image/png,image/jpeg,image/webp">
                    <flux:button variant="primary">
                        <span wire:loading.remove wire:target="photo">{{ $user->avatar_path ? 'Replace photo' : 'Upload photo' }}</span>
                        <span wire:loading wire:target="photo">Uploading…</span>
                    </flux:button>
                </flux:file-upload>
            </div>
        </div>
    </section>

    <flux:separator variant="subtle" />

    {{-- Personal details (read-only, managed by admins) --}}
    <section class="settings-section">
        <div>
            <flux:heading size="lg">Personal details</flux:heading>
            <flux:subheading>Managed by your administrator. Contact them to make changes.</flux:subheading>
        </div>

        <div class="settings-body">
            <flux:input
                :value="$user->name"
                label="Full name"
                description="Your name as it appears on documents and records."
                variant="filled"
                readonly
            />

            <flux:input
                :value="$user->email"
                type="email"
                label="Email"
                description="Used to sign in and for account notifications."
                variant="filled"
                readonly
            />
        </div>
    </section>

    <flux:separator variant="subtle" />

    {{-- Account (read-only) --}}
    <section class="settings-section">
        <div>
            <flux:heading size="lg">Account</flux:heading>
            <flux:subheading>Details about your SKIM account.</flux:subheading>
        </div>

        <div class="setting-rows">
            <div class="setting-row">
                <div>
                    <flux:heading>Account ID</flux:heading>
                    <flux:text>Your unique SKIM identifier.</flux:text>
                </div>
                <flux:text variant="strong" class="tabular">{{ str_pad($user->id, 5, '0', STR_PAD_LEFT) }}</flux:text>
            </div>

            <flux:separator variant="subtle" />

            <div class="setting-row">
                <div>
                    <flux:heading>Email status</flux:heading>
                    <flux:text>Whether your email address has been confirmed.</flux:text>
                </div>
                @if ($user->email_verified_at)
                    <flux:badge color="green" size="sm">Verified</flux:badge>
                @else
                    <flux:badge color="zinc" size="sm">Not verified</flux:badge>
                @endif
            </div>

            <flux:separator variant="subtle" />

            <div class="setting-row">
                <div>
                    <flux:heading>Member since</flux:heading>
                    <flux:text>When your account was created.</flux:text>
                </div>
                <flux:text variant="strong">{{ $user->created_at->format('j M Y') }}</flux:text>
            </div>

            <flux:separator variant="subtle" />

            <div class="setting-row">
                <div>
                    <flux:heading>Last updated</flux:heading>
                    <flux:text>The last change to your account.</flux:text>
                </div>
                <flux:text variant="strong">{{ $user->updated_at->format('j M Y') }}</flux:text>
            </div>
        </div>
    </section>
</div>
