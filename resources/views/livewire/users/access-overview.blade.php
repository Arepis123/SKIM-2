{{-- Super Admin > Users > Access overview: who can do what, module by module, then who approves, ticks and stands in, for
     management or audit reviews --}}
<div class="list-page">
    <x-breadcrumbs :items="[
        ['label' => 'Super Admin'],
        ['label' => 'Users', 'href' => route('users.index')],
        ['label' => 'Access Overview'],
    ]" />

    <div class="list-header">
        <div>
            <flux:heading size="xl" level="1">Access Overview</flux:heading>
            <flux:subheading>What each user can do in SKIM: in each module, full (add, change and delete) or view only, and in approvals. For management or audit reviews.</flux:subheading>
        </div>

        <flux:button wire:click="export">Export for Excel</flux:button>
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
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell :colspan="count($columns) + 1">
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

    @if ($this->usersWithDuties->isNotEmpty())
        <flux:card class="table-card">
            <div class="card-header">
                <div>
                    <flux:heading>Approvals and Status Lists</flux:heading>
                    <flux:text class="card-header-text">
                        Who approves each step, who ticks each status, and who is away or stands in. Set in Super Admin >
                        <flux:link :href="route('configuration', 'approval-steps')" wire:navigate>Configuration</flux:link>
                    </flux:text>
                </div>
            </div>

            <flux:table bleed>
                <flux:table.columns>
                    <flux:table.column>User</flux:table.column>
                    <flux:table.column>Approves</flux:table.column>
                    <flux:table.column>Status lists</flux:table.column>
                    <flux:table.column>Stand-ins</flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @foreach ($this->usersWithDuties as $user)
                        <flux:table.row :key="'duties-'.$user->id" class="align-top">
                            <flux:table.cell class="cell-name">
                                <flux:link :href="route('users.edit', $user)" variant="ghost" wire:navigate class="user-name">{{ $user->name }}</flux:link>
                            </flux:table.cell>
                            @foreach ($user->dutyNotes() as $kind => $lines)
                                <flux:table.cell class="cell-wrap" wire:key="duties-{{ $user->id }}-{{ $kind }}">
                                    @forelse ($lines as $line)
                                        <div>{{ $line }}</div>
                                    @empty
                                        –
                                    @endforelse
                                </flux:table.cell>
                            @endforeach
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        </flux:card>
    @endif
</div>
