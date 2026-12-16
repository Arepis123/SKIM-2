{{-- Super Admin > Activity Logs: who added, changed, deleted, exported or downloaded what, newest first --}}
<div class="list-page">
    <x-breadcrumbs :items="[
        ['label' => 'Super Admin'],
        ['label' => 'Activity Logs'],
    ]" />

    <div class="list-header">
        <div>
            <flux:heading size="xl" level="1">Activity Logs</flux:heading>
            <flux:subheading>Who added, changed or deleted what in SKIM, with each change before and after, and every export and document download. Kept for {{ \App\Models\ActivityLog::KEEP_YEARS }} years. Sign-ins are on each user's page.</flux:subheading>
        </div>
    </div>

    <div class="filter-area">
        <div class="list-filters activity-filters">
            <flux:input wire:model.live.debounce.300ms="search" icon="search" placeholder="Search records..." clearable class="list-search" />

            <flux:select wire:model.live="user" variant="listbox" searchable placeholder="Anyone" class="list-status" clearable>
                <flux:select.option :value="\App\Livewire\ActivityLogs\Index::BY_SKIM">{{ \App\Models\ActivityLog::SKIM }}</flux:select.option>
                @foreach ($this->users as $person)
                    <flux:select.option :value="(string) $person->id" wire:key="who-{{ $person->id }}">{{ $person->name }}</flux:select.option>
                @endforeach
            </flux:select>

            <flux:select wire:model.live="module" variant="listbox" placeholder="Any module" class="list-status" clearable>
                @foreach (\App\Models\ActivityLog::MODULE_LABELS as $key => $label)
                    <flux:select.option :value="$key">{{ $label }}</flux:select.option>
                @endforeach
            </flux:select>

            <flux:select wire:model.live="action" variant="listbox" placeholder="Any action" class="list-status" clearable>
                @foreach (\App\Models\ActivityLog::ACTIONS as $key => $meta)
                    <flux:select.option :value="$key">{{ $meta['label'] }}</flux:select.option>
                @endforeach
            </flux:select>

            <flux:select wire:model.live="type" variant="listbox" searchable placeholder="Any record" class="list-status" clearable>
                @foreach ($this->types as $key => $label)
                    <flux:select.option :value="$key" wire:key="type-{{ $key }}">{{ $label }}</flux:select.option>
                @endforeach
            </flux:select>

            <flux:date-picker wire:model.live="range" mode="range" with-presets presets="today yesterday last7Days last30Days thisMonth lastMonth yearToDate allTime"
                placeholder="Any day" clearable :max="today()->toDateString()" class="activity-days" />

            @if ($this->hasFilters())
                <flux:button variant="filled" icon="x" wire:click="clearFilters">Clear filters</flux:button>
            @endif
        </div>
    </div>

    @php $pages = $this->pages; @endphp

    <flux:card class="table-card">
        <flux:table :paginate="$this->logs" bleed>
            <flux:table.columns>
                <flux:table.column>When</flux:table.column>
                <flux:table.column>Who</flux:table.column>
                <flux:table.column>Action</flux:table.column>
                <flux:table.column>Record</flux:table.column>
                <flux:table.column>What</flux:table.column>
                <flux:table.column sticky class="sticky-col"><span class="sr-only">Details</span></flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($this->logs as $log)
                    <flux:table.row :key="$log->id" class="hover-row">
                        <flux:table.cell class="tabular">{{ $log->occurred_at->format('d M Y, h:i A') }}</flux:table.cell>
                        <flux:table.cell>
                            @if ($log->user_id)
                                <flux:link :href="route('users.edit', $log->user_id)" variant="ghost" wire:navigate>{{ $log->user_name }}</flux:link>
                            @else
                                <span class="activity-system">{{ $log->user_name }}</span>
                            @endif
                            @if ($log->ip_address)
                                <flux:text size="sm" class="tabular">{{ $log->ip_address }}</flux:text>
                            @endif
                        </flux:table.cell>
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
                        <flux:table.cell sticky class="sticky-col">
                            @if ($log->fields)
                                <flux:button size="sm" variant="ghost" icon="eye" wire:click="view({{ $log->id }})" aria-label="See the changes">Changes</flux:button>
                            @endif
                        </flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="6">
                            <div class="table-empty">
                                <flux:heading>Nothing recorded</flux:heading>
                                <flux:text>{{ $this->hasFilters() ? 'Try other filters, or clear them.' : 'What staff add, change, delete, export and download shows here.' }}</flux:text>
                            </div>
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </flux:card>

    {{-- What one entry changed, field by field --}}
    <flux:modal name="activity-details" variant="flyout" class="application-flyout">
        @if ($viewing = $this->viewing)
            <div>
                <flux:heading size="lg">{{ $viewing->subject_name ?? $viewing->actionLabel() }}</flux:heading>
                <div class="status-now">
                    <flux:badge size="sm" :color="$viewing->actionColor()">{{ $viewing->actionLabel() }}</flux:badge>
                    @if ($viewing->subjectTypeLabel())
                        <flux:text>{{ $viewing->subjectTypeLabel() }}</flux:text>
                    @endif
                </div>
                <flux:text class="card-header-text">
                    By {{ $viewing->user_name }} on {{ $viewing->occurred_at->format('d M Y, h:i A') }}{{ $viewing->ip_address ? ', from '.$viewing->ip_address : '' }}.
                </flux:text>
            </div>

            <flux:table class="table-compact activity-fields">
                <flux:table.columns>
                    <flux:table.column>Field</flux:table.column>
                    @if ($viewing->action !== 'created')
                        <flux:table.column>Before</flux:table.column>
                    @endif
                    @if ($viewing->action !== 'deleted')
                        <flux:table.column>{{ $viewing->action === 'created' ? 'Value' : 'After' }}</flux:table.column>
                    @endif
                </flux:table.columns>
                <flux:table.rows>
                    @foreach ($viewing->fields as $field => [$before, $after])
                        <flux:table.row :key="'field-'.$field">
                            <flux:table.cell>{{ \App\Models\ActivityLog::fieldLabel($field) }}</flux:table.cell>
                            @if ($viewing->action !== 'created')
                                <flux:table.cell class="activity-value">{{ $before ?? '–' }}</flux:table.cell>
                            @endif
                            @if ($viewing->action !== 'deleted')
                                <flux:table.cell class="activity-value">{{ $after ?? '–' }}</flux:table.cell>
                            @endif
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        @endif
    </flux:modal>
</div>
