{{-- Super Admin > Users: everyone who signs in to SKIM, their position and what they can do --}}
<div class="list-page">
    <x-breadcrumbs :items="[
        ['label' => 'Super Admin'],
        ['label' => 'Users', 'href' => route('users.index')],
    ]" />

    <div class="list-header">
        <div>
            <flux:heading size="xl" level="1">Users</flux:heading>
            <flux:subheading>Who signs in to SKIM, and what each can do. A new user is emailed a link to set their password. Someone who has left is deactivated: they can't sign in, and their name stays on their work.</flux:subheading>
        </div>

        <div class="detail-actions">
            <flux:button :href="route('users.access')" wire:navigate>Access overview</flux:button>
            <flux:button variant="primary" :href="route('users.create')" wire:navigate>Add user</flux:button>
        </div>
    </div>

    <div class="filter-area">
        <div class="list-filters">
            <flux:input wire:model.live.debounce.300ms="search" icon="search" placeholder="Search name or email..." clearable class="list-search" />

            <flux:select wire:model.live="role" variant="listbox" placeholder="Any role" class="list-status" clearable>
                @foreach (\App\Models\User::ROLES as $key => $meta)
                    <flux:select.option :value="$key">{{ $meta['label'] }}</flux:select.option>
                @endforeach
            </flux:select>

            <flux:select wire:model.live="status" variant="listbox" placeholder="Any status" class="list-status" clearable>
                @foreach (\App\Livewire\Users\Index::STATUSES as $key => $label)
                    <flux:select.option :value="$key">{{ $label }}</flux:select.option>
                @endforeach
            </flux:select>

            @if ($this->hasFilters())
                <flux:button variant="filled" wire:click="clearFilters">Clear filters</flux:button>
            @endif
        </div>
    </div>

    <flux:card class="table-card">
        <flux:table :paginate="$this->users" bleed>
            <flux:table.columns>
                <flux:table.column>User</flux:table.column>
                <flux:table.column>Position</flux:table.column>
                <flux:table.column>Access</flux:table.column>
                <flux:table.column>Approves</flux:table.column>
                <flux:table.column>Last signed in</flux:table.column>
                <flux:table.column>Status</flux:table.column>
                <flux:table.column sticky class="sticky-col"><span class="sr-only">Actions</span></flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($this->users as $user)
                    @php $isMe = $user->is(auth()->user()); @endphp
                    <flux:table.row :key="$user->id" class="hover-row">
                        <flux:table.cell class="cell-name">
                            <div class="user-cell">
                                <flux:avatar size="sm" :src="$user->avatarUrl()" :name="$user->name" :initials="$user->initials()" color="auto"/>
                                <div>
                                    <flux:link :href="route('users.edit', $user)" variant="ghost" wire:navigate class="user-name">{{ $user->name }}</flux:link>
                                    @if ($isMe)
                                        <flux:badge size="sm" color="zinc" inset="top bottom">You</flux:badge>
                                    @endif
                                    <flux:text size="sm">{{ $user->email }}</flux:text>
                                </div>
                            </div>
                        </flux:table.cell>
                        <flux:table.cell>{{ $user->rankLabel() ?? '–' }}</flux:table.cell>
                        <flux:table.cell class="user-access">
                            <flux:badge size="sm" inset="top bottom" :color="match ($user->role) { 'super_admin' => 'violet', 'management' => 'blue', default => 'zinc' }">{{ $user->roleLabel() }}</flux:badge>
                            <flux:text size="sm">{{ $user->accessSummary() }}</flux:text>
                        </flux:table.cell>
                        <flux:table.cell class="cell-wrap">{{ $user->approvesLabel() ?? '–' }}</flux:table.cell>
                        <flux:table.cell>
                            @if ($signedIn = $user->last_signed_in_at)
                                <flux:tooltip :content="$signedIn->format('d M Y, h:i A')">
                                    <span @class(['expiry-soon' => ! $user->isDeactivated() && $signedIn->lt(now()->subDays(\App\Models\User::DORMANT_DAYS))])>{{ $signedIn->diffForHumans() }}</span>
                                </flux:tooltip>
                            @else
                                {{ $user->isInvited() ? 'Never' : '–' }}
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>
                            @if ($user->isDeactivated())
                                <flux:badge size="sm" color="zinc" inset="top bottom">Deactivated {{ $user->deactivated_at->format('d M Y') }}</flux:badge>
                            @elseif ($user->isInvited())
                                <flux:tooltip content="Hasn't set a password from the emailed link yet">
                                    <flux:badge size="sm" color="amber" inset="top bottom">Invited</flux:badge>
                                </flux:tooltip>
                            @else
                                <flux:badge size="sm" color="green" inset="top bottom">Active</flux:badge>
                            @endif
                            @if ($user->access_until && ! $user->isDeactivated())
                                <flux:text size="sm" class="user-until">Until {{ $user->access_until->format('d M Y') }}</flux:text>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell sticky class="sticky-col" align="end">
                            <flux:dropdown position="bottom" align="end">
                                <flux:button variant="ghost" size="sm" icon="ellipsis" inset="top bottom" :aria-label="'Actions for '.$user->name" />
                                <flux:menu>
                                    <flux:menu.item icon="pencil" :href="route('users.edit', $user)" wire:navigate>Edit</flux:menu.item>
                                    @unless ($user->isDeactivated())
                                        <flux:menu.item icon="mail" wire:click="sendLink({{ $user->id }})">
                                            {{ $user->isInvited() ? 'Email the link again' : 'Email a link to set a new password' }}
                                        </flux:menu.item>
                                    @endunless
                                    @unless ($isMe || $user->isDeactivated() || $user->isInvited())
                                        <flux:menu.item icon="log-out" wire:click="confirmSignOut({{ $user->id }})">Sign out everywhere</flux:menu.item>
                                    @endunless
                                    @unless ($isMe)
                                        <flux:menu.separator />
                                        @if ($user->isDeactivated())
                                            <flux:menu.item icon="undo-2" wire:click="reactivate({{ $user->id }})">Reactivate</flux:menu.item>
                                        @else
                                            <flux:menu.item icon="user-x" wire:click="confirmDeactivate({{ $user->id }})">Deactivate</flux:menu.item>
                                        @endif
                                        <flux:menu.item icon="trash" variant="danger" wire:click="delete({{ $user->id }})" wire:confirm="Delete {{ $user->name }} for good? Only a user who has done nothing in SKIM can be deleted.">Delete</flux:menu.item>
                                    @endunless
                                </flux:menu>
                            </flux:dropdown>
                        </flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell :colspan="7">
                            <div class="table-empty">
                                <flux:heading>No users found</flux:heading>
                                <flux:text>Try a different search or clear the filters.</flux:text>
                                <flux:button size="sm" wire:click="clearFilters">Clear filters</flux:button>
                            </div>
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </flux:card>

    {{-- Deactivate: first what only they do, as it waits without them --}}
    <flux:modal name="deactivate-user" class="save-view-modal">
        @if ($deactivation = $this->deactivation)
            @php $leaving = $deactivation['user']; @endphp
            <div class="modal-form">
                <div>
                    <flux:heading size="lg">Deactivate {{ $leaving->name }}?</flux:heading>
                    <flux:text class="card-header-text">They're signed out, and can't sign in until reactivated. Their name stays on their work.</flux:text>
                </div>

                @if ($deactivation['approves'])
                    <flux:callout color="red" icon="triangle-exclamation-point" :heading="count($deactivation['approves']) === 1 ? 'They approve a step' : 'They approve '.count($deactivation['approves']).' steps'">
                        <flux:callout.text>
                            {{ implode('; ', $deactivation['approves']) }}. Only Super Admins can decide what reaches {{ count($deactivation['approves']) === 1 ? 'it' : 'them' }}
                            until you pick someone else in <flux:link :href="route('configuration', 'approval-steps')" wire:navigate>Approval Steps</flux:link>.
                        </flux:callout.text>
                    </flux:callout>
                @endif

                @if ($deactivation['standsIn'])
                    <flux:callout color="red" icon="triangle-exclamation-point" heading="They stand in for someone who is away">
                        <flux:callout.text>
                            {{ implode('; ', $deactivation['standsIn']) }}. Name someone else in <flux:link :href="route('configuration', 'stand-ins')" wire:navigate>Stand-Ins</flux:link>.
                        </flux:callout.text>
                    </flux:callout>
                @endif

                @if ($deactivation['ticks'])
                    <flux:callout color="zinc" icon="user-check" heading="They're on status lists">
                        <flux:callout.text>{{ implode('; ', $deactivation['ticks']) }}. They can no longer tick {{ count($deactivation['ticks']) === 1 ? 'it' : 'them' }}.</flux:callout.text>
                    </flux:callout>
                @endif

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="filled">Cancel</flux:button>
                    </flux:modal.close>
                    <flux:button variant="danger" wire:click="deactivate({{ $leaving->id }})">Deactivate</flux:button>
                </div>
            </div>
        @endif
    </flux:modal>

    @include('livewire.users.partials.sign-out-modal')
</div>
