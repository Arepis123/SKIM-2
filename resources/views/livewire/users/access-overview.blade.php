{{-- Super Admin > Users > Access overview: who can do what, module by module, for management or audit reviews --}}
<div class="list-page">
    <x-breadcrumbs :items="[
        ['label' => 'Super Admin'],
        ['label' => 'Users', 'href' => route('users.index')],
        ['label' => 'Access overview'],
    ]" />

    <div class="list-header">
        <div>
            <flux:heading size="xl" level="1">Access overview</flux:heading>
            <flux:subheading>What each user can do in SKIM: in each module, full (add, change and delete) or view only. For management or audit reviews.</flux:subheading>
        </div>

        <flux:button icon="download" wire:click="export">Export for Excel</flux:button>
    </div>

    <div class="filter-area">
        <div class="list-filters">
            <flux:select wire:model.live="role" variant="listbox" placeholder="Any role" class="list-status" clearable>
                @foreach (\App\Models\User::ROLES as $key => $meta)
                    <flux:select.option :value="$key">{{ $meta['label'] }}</flux:select.option>
                @endforeach
            </flux:select>

            <div class="access-switch">
                <flux:switch wire:model.live="withDeactivated" label="Show deactivated users" align="left" />
            </div>
        </div>
    </div>

    @php $columns = \App\Livewire\Users\AccessOverview::columns(); @endphp

    <flux:card class="table-card">
        <flux:table bleed>
            <flux:table.columns>
                <flux:table.column>User</flux:table.column>
                @foreach ($columns as $label)
                    <flux:table.column align="center" class="access-col">{{ $label }}</flux:table.column>
                @endforeach
                <flux:table.column>Approval step</flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($this->users as $user)
                    <flux:table.row :key="$user->id">
                        <flux:table.cell class="cell-name">
                            <flux:link :href="route('users.edit', $user)" variant="ghost" wire:navigate class="user-name">{{ $user->name }}</flux:link>
                            {{-- Role, and the status unless simply active --}}
                            <flux:text size="sm">
                                {{ collect([
                                    $user->roleLabel(),
                                    $this->statusLabel($user) === 'Active' ? null : $this->statusLabel($user),
                                    $user->access_until && ! $user->isDeactivated() ? 'until '.$user->access_until->format('d M Y') : null,
                                ])->filter()->join(' · ') }}
                            </flux:text>
                        </flux:table.cell>
                        @foreach ($columns as $key => $label)
                            @php $access = $this->access($user, $key); @endphp
                            <flux:table.cell align="center" wire:key="access-{{ $user->id }}-{{ $key }}">
                                @if ($access === '–')
                                    <span class="access-none" aria-label="No">–</span>
                                @else
                                    <flux:badge size="sm" inset="top bottom" :color="$access === 'View only' ? 'amber' : 'green'">{{ $access }}</flux:badge>
                                @endif
                            </flux:table.cell>
                        @endforeach
                        <flux:table.cell>{{ $user->positionLabel() ?? '–' }}</flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell :colspan="count($columns) + 2">
                            <div class="table-empty">
                                <flux:heading>No users found</flux:heading>
                                <flux:text>Try a different role, or show deactivated users.</flux:text>
                            </div>
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </flux:card>
</div>
