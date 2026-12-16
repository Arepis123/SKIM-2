{{-- Super Admin > Users > Add user, or Edit: who they are, then what they can do --}}
<div class="list-page">
    @php
        $editing = $this->editing;
        $isSelf = $this->isSelf();
    @endphp

    <x-breadcrumbs :items="[
        ['label' => 'Super Admin'],
        ['label' => 'Users', 'href' => route('users.index')],
        ['label' => $editing ? $editing->name : 'Add user'],
    ]" />

    <div>
        <flux:heading size="xl" level="1">{{ $editing ? 'Edit '.$editing->name : 'Add user' }}</flux:heading>
        <flux:subheading>
            @if (! $editing)
                They are emailed a link to set their password, and can sign in once they have.
            @elseif ($editing->isDeactivated())
                Deactivated on {{ $editing->deactivated_at->format('d M Y') }}: they can't sign in until reactivated from the list.
            @elseif ($editing->isInvited())
                Invited: they haven't set a password from the emailed link yet.
            @else
                A change applies from their next page.
            @endif
        </flux:subheading>
    </div>

    <form wire:submit="submit" class="application-form">
        <flux:card size="sm">
            <flux:heading>Details</flux:heading>
            <div class="form-grid card-form">
                <flux:input wire:model="name" label="Full name" maxlength="100" />
                <flux:input wire:model="email" type="email" label="Email" maxlength="255" description:trailing="They sign in with it, and the link is sent to it." />
                <flux:select wire:model="rank" variant="listbox" label="Position" placeholder="Choose a position" clearable description:trailing="Their position in CLAB. Those whose position is CEO decide approval requests; otherwise it doesn't change what they can do.">
                    @foreach (\App\Models\User::RANKS as $key => $label)
                        <flux:select.option :value="$key">{{ $label }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>
        </flux:card>

        <flux:card size="sm">
            <flux:heading>Access</flux:heading>
            <flux:text class="card-header-text">What they can do in SKIM.</flux:text>

            <div class="card-form user-access-form">
                @if ($isSelf)
                    <flux:callout icon="lock" color="zinc" text="You can't change your own role, modules or access end date, so SKIM always has a Super Admin." />
                @elseif ($this->copySources->isNotEmpty())
                    <div>
                        <flux:select wire:model.live="copyFrom" variant="listbox" searchable label="Copy access from" placeholder="Pick a colleague" class="user-position"
                            description="Fills in their role, modules, view only and approval step below, to check before saving. Not their position.">
                            @foreach ($this->copySources as $colleague)
                                <flux:select.option :value="$colleague->id" wire:key="copy-{{ $colleague->id }}">{{ $colleague->name }}</flux:select.option>
                            @endforeach
                        </flux:select>
                        @if ($copiedFrom)
                            <flux:text size="sm" class="user-copied">Copied from {{ $copiedFrom }}. Check it, then {{ $editing ? 'save' : 'add the user' }}.</flux:text>
                        @endif
                    </div>
                @endif

                <flux:radio.group wire:model.live="role" label="Role" variant="cards" class="max-sm:flex-col" :disabled="$isSelf">
                    @foreach (\App\Models\User::ROLES as $key => $meta)
                        <flux:radio :value="$key" :label="$meta['label']" :description="$meta['description']" />
                    @endforeach
                </flux:radio.group>

                @if ($this->picksModules())
                    <flux:field>
                        <flux:label>Modules</flux:label>
                        <flux:description>The modules they open, in the menu, on Home and in search. The others are closed to them, by link too.</flux:description>
                        <flux:checkbox.group wire:model.live="modules" :disabled="$isSelf" class="module-checks">
                            <flux:checkbox.all label="All modules" class="module-checks-all" />
                            @foreach (\App\Models\User::MODULES as $key => $label)
                                <flux:checkbox :value="$key" :label="$label" />
                            @endforeach
                        </flux:checkbox.group>
                        <flux:error name="modules" />
                    </flux:field>

                    @if ($modules)
                        <flux:field>
                            <flux:label>View only</flux:label>
                            <flux:description>Of the modules ticked, those they only look at: they see everything there, but can't add, change or delete anything.</flux:description>
                            <flux:checkbox.group wire:model.live="viewOnly" :disabled="$isSelf" class="module-checks">
                                @foreach (array_intersect_key(\App\Models\User::MODULES, array_flip($modules)) as $key => $label)
                                    <flux:checkbox :value="$key" :label="$label" wire:key="view-only-{{ $key }}" />
                                @endforeach
                            </flux:checkbox.group>
                            <flux:error name="viewOnly.*" />
                        </flux:field>
                    @endif

                    @if ($this->hasApprovalModule())
                        <div>
                            <flux:select wire:model.live="position" variant="listbox" label="Approval step" placeholder="None" clearable class="user-position"
                                description="Their step in the Local Transfer, VDR and Renewal approvals, for the modules ticked and not view only: SKIM sends them what is waiting for it. The CEO's step is for those whose position is CEO.">
                                @foreach (\App\Models\User::POSITIONS as $key => $label)
                                    <flux:select.option :value="$key">{{ $label }}</flux:select.option>
                                @endforeach
                            </flux:select>

                            @if ($steps = $this->stepsInChains())
                                <ul class="user-steps">
                                    @foreach ($steps as $line)
                                        <li wire:key="step-{{ $loop->index }}">{{ $line }}</li>
                                    @endforeach
                                </ul>
                            @endif
                        </div>
                    @endif
                @endif

                <flux:date-picker wire:model="accessUntil" label="Access until" placeholder="No end" clearable :min="today()->toDateString()" :disabled="$isSelf" class="user-position"
                    description:trailing="For auditors, interns or contract staff: the last day they may sign in. The day after, the account deactivates itself and Super Admins are told." />
            </div>
        </flux:card>

        <div class="settings-actions">
            <flux:button variant="ghost" :href="route('users.index')" wire:navigate>Cancel</flux:button>
            <flux:button type="submit" variant="primary">{{ $editing ? 'Save' : 'Add user and email the link' }}</flux:button>
        </div>
    </form>

    {{-- Sign-ins: when, and from which browser, with any wrong passwords; "Sign out everywhere" for a lost device --}}
    @if ($editing && ! $editing->isInvited())
        <flux:card size="sm" class="table-card">
            <div class="card-header">
                <div>
                    <flux:heading>Sign-ins</flux:heading>
                    <flux:text class="card-header-text">
                        {{ $editing->last_signed_in_at ? 'Last signed in '.$editing->last_signed_in_at->format('d M Y, h:i A').'.' : 'No sign-in recorded yet.' }}
                        @if ($wrong = $this->wrongPasswords)
                            {{ $wrong }} wrong {{ str('password')->plural($wrong) }} in the last 30 days.
                        @endif
                        @if ($editing->signed_out_everywhere_at)
                            Signed out everywhere on {{ $editing->signed_out_everywhere_at->format('d M Y, h:i A') }}.
                        @endif
                    </flux:text>
                </div>

                @unless ($isSelf || $editing->isDeactivated())
                    <flux:button size="sm" icon="log-out" wire:click="confirmSignOut({{ $editing->id }})">Sign out everywhere</flux:button>
                @endunless
            </div>

            <flux:table bleed container:class="directors-table" class="table-compact">
                <flux:table.columns>
                    <flux:table.column>When</flux:table.column>
                    <flux:table.column>Result</flux:table.column>
                    <flux:table.column>Browser</flux:table.column>
                    <flux:table.column>IP address</flux:table.column>
                </flux:table.columns>
                <flux:table.rows>
                    @forelse ($this->signIns as $signIn)
                        <flux:table.row :key="'sign-in-'.$signIn->id">
                            <flux:table.cell class="tabular">{{ $signIn->attempted_at->format('d M Y, h:i A') }}</flux:table.cell>
                            <flux:table.cell>
                                <flux:badge size="sm" :color="$signIn->outcomeColor()" inset="top bottom">{{ $signIn->outcomeLabel() }}</flux:badge>
                            </flux:table.cell>
                            <flux:table.cell>{{ $signIn->browser() }}</flux:table.cell>
                            <flux:table.cell class="tabular">{{ $signIn->ip_address ?? '–' }}</flux:table.cell>
                        </flux:table.row>
                    @empty
                        <flux:table.row>
                            <flux:table.cell colspan="4">
                                <div class="table-empty">
                                    <flux:heading>No sign-ins recorded</flux:heading>
                                    <flux:text>SKIM keeps each sign-in for a year.</flux:text>
                                </div>
                            </flux:table.cell>
                        </flux:table.row>
                    @endforelse
                </flux:table.rows>
            </flux:table>
        </flux:card>

        {{-- Activity: the latest of what they did, with the rest in Super Admin > Activity Logs --}}
        <flux:card size="sm" class="table-card">
            <div class="card-header">
                <div>
                    <flux:heading>Activity</flux:heading>
                    <flux:text class="card-header-text">What they added, changed, deleted, exported or downloaded, latest first.</flux:text>
                </div>

                <flux:button size="sm" icon="clipboard-list" :href="route('activity-logs', ['user' => $editing->id])" wire:navigate>View all</flux:button>
            </div>

            @php $pages = \App\Models\ActivityLog::pagesFor($this->activity); @endphp

            <flux:table bleed container:class="directors-table" class="table-compact">
                <flux:table.columns>
                    <flux:table.column>When</flux:table.column>
                    <flux:table.column>Action</flux:table.column>
                    <flux:table.column>Record</flux:table.column>
                    <flux:table.column>What</flux:table.column>
                </flux:table.columns>
                <flux:table.rows>
                    @forelse ($this->activity as $log)
                        <flux:table.row :key="'activity-'.$log->id">
                            <flux:table.cell class="tabular">{{ $log->occurred_at->format('d M Y, h:i A') }}</flux:table.cell>
                            <flux:table.cell>
                                <flux:badge size="sm" :color="$log->actionColor()" inset="top bottom">{{ $log->actionLabel() }}</flux:badge>
                            </flux:table.cell>
                            <flux:table.cell class="cell-name">
                                @if ($log->subject_type)
                                    @if (isset($pages[$log->id]))
                                        <flux:link :href="$pages[$log->id]" variant="ghost" wire:navigate>{{ $log->subject_name }}</flux:link>
                                    @else
                                        {{ $log->subject_name }}
                                    @endif
                                    <flux:text size="sm">{{ $log->subjectTypeLabel() }}</flux:text>
                                @else
                                    <span class="access-none">–</span>
                                @endif
                            </flux:table.cell>
                            <flux:table.cell class="activity-what">{{ $log->summary() }}</flux:table.cell>
                        </flux:table.row>
                    @empty
                        <flux:table.row>
                            <flux:table.cell colspan="4">
                                <div class="table-empty">
                                    <flux:heading>Nothing recorded yet</flux:heading>
                                    <flux:text>SKIM keeps what each user does for {{ \App\Models\ActivityLog::KEEP_YEARS }} years.</flux:text>
                                </div>
                            </flux:table.cell>
                        </flux:table.row>
                    @endforelse
                </flux:table.rows>
            </flux:table>
        </flux:card>

        @include('livewire.users.partials.sign-out-modal')
    @endif
</div>
