{{-- Overview tab: the worker at a glance, labour compliance, status history and leave.
     Worker card, 3 to a row: each passport and permit no. beside its expiry, the two pairs one above the other. --}}
@php
    $activity = $this->activity();
    $employer = $worker->contractor;
@endphp

<div class="detail-grid">
    <flux:card size="sm">
        <flux:heading>Worker</flux:heading>
        <div>
            <div>
                <flux:text>Name</flux:text>
                <flux:heading>{{ $worker->name }}</flux:heading>
            </div>

            <div>
                <flux:text>Passport no.</flux:text>
                <flux:heading>{{ $worker->passport_no }}</flux:heading>
            </div>

            <div>
                <flux:text>Passport expiry</flux:text>
                <x-expiry-date :date="$worker->passport_expires_at" field />
            </div>

            <div>
                <flux:text>Nationality</flux:text>
                <flux:heading>{{ $worker->nationality }}</flux:heading>
            </div>

            <div>
                <flux:text>Permit no. (PLKS)</flux:text>
                <flux:heading>{{ $worker->permit_no ?? '—' }}</flux:heading>
            </div>

            <div>
                <flux:text>Permit expiry</flux:text>
                <x-expiry-date :date="$worker->permit_expires_at" field />
            </div>

            <div>
                <flux:text>Gender</flux:text>
                <flux:heading>{{ $worker->genderLabel() ?? '—' }}</flux:heading>
            </div>

            <div>
                <flux:text>Age</flux:text>
                <flux:heading>{{ $worker->age() ?? '—' }}</flux:heading>
            </div>

            <div>
                <flux:text>Worker type</flux:text>
                <flux:heading>{{ $worker->typeLabel() }}</flux:heading>
            </div>

            <div class="sm:col-span-2">
                <flux:text>Employer</flux:text>
                <flux:heading>
                    <flux:link :href="route('contractors.show', $employer)" wire:navigate>{{ $employer->name }}</flux:link>
                </flux:heading>
            </div>

            <div>
                <flux:text>Work trades</flux:text>
                <div>
                    @forelse ($worker->workTradeLabels() as $trade)
                        <flux:badge size="sm">{{ $trade }}</flux:badge>
                    @empty
                        <flux:heading>—</flux:heading>
                    @endforelse
                </div>
            </div>

            <div>
                <flux:text>Salary</flux:text>
                <flux:heading>{{ $worker->salary ? 'RM '.number_format($worker->salary, 2) : '—' }}</flux:heading>
            </div>

            <div>
                <flux:text>Phone</flux:text>
                <flux:heading>{{ $worker->phone ?? '—' }}</flux:heading>
            </div>

            <div>
                <flux:text>Person in charge (CLAB)</flux:text>
                <flux:heading>{{ $worker->person_in_charge ?? '—' }}</flux:heading>
            </div>
        </div>
    </flux:card>

    <flux:card size="sm" class="activity-card">
        <div class="card-header">
            <flux:heading>Activity</flux:heading>
            <flux:modal.trigger name="activity-log">
                <flux:button variant="subtle" size="xs" inset="top bottom right">View more</flux:button>
            </flux:modal.trigger>
        </div>
        <flux:timeline align="start" class="activity">
            @foreach (array_slice($activity, 0, 6) as $event)
                <flux:timeline.item>
                    <flux:timeline.indicator :color="($event['alert'] ?? false) ? 'red' : null">
                        <flux:icon :name="$event['icon']" variant="micro" />
                    </flux:timeline.indicator>
                    <flux:timeline.content>
                        <div class="activity-row">
                            <flux:text variant="strong">{{ $event['title'] }}</flux:text>
                            <div class="shrink-0 whitespace-nowrap">
                                <flux:text>{{ $event['date']->format('d M Y') }}</flux:text>
                            </div>
                        </div>
                    </flux:timeline.content>
                </flux:timeline.item>
            @endforeach
        </flux:timeline>
    </flux:card>
</div>

{{-- Labour compliance: A (available) / N/A (not available) on the legacy form --}}
@php
    $checks = $worker->compliance();
    $missing = collect($checks)->reject(fn ($c) => $c['ok'])->count();
@endphp
<flux:card size="sm">
    <flux:heading>Labour compliance</flux:heading>
    <flux:text class="card-header-text">
        {{ $missing ? $missing.' of '.count($checks).' not in place.' : 'All in place.' }}
    </flux:text>
    <div>
        @foreach ($checks as $key => $check)
            <div wire:key="check-{{ $key }}">
                <flux:text>{{ $check['label'] }}</flux:text>
                <flux:badge size="sm" :color="$check['ok'] ? 'green' : 'red'">{{ $check['ok'] ? 'Available' : 'Not available' }}</flux:badge>
                <flux:text size="sm">{{ $check['note'] }}</flux:text>
            </div>
        @endforeach
    </div>
</flux:card>

{{-- Status history (the legacy "View Status History") --}}
@php $history = $worker->statusChanges; @endphp
<flux:card size="sm" class="table-card">
    <div class="card-header">
        <div>
            <flux:heading>Status history</flux:heading>
            <flux:text class="card-header-text">Every change to the worker's movement status, with the reason and who made it.</flux:text>
        </div>

        @can('edit-module', 'labour')
            <flux:button size="sm" variant="primary" :href="route('labour.change-status', ['worker' => $worker->id])" wire:navigate>Change status</flux:button>
        @endcan
    </div>

    <flux:table bleed container:class="directors-table" class="table-compact">
        <flux:table.columns>
            <flux:table.column>Date</flux:table.column>
            <flux:table.column>From</flux:table.column>
            <flux:table.column>To</flux:table.column>
            <flux:table.column>Reason</flux:table.column>
            <flux:table.column>Changed by</flux:table.column>
        </flux:table.columns>

        <flux:table.rows>
            @forelse ($history as $change)
                <flux:table.row :key="'status-'.$change->id" class="hover-row">
                    <flux:table.cell class="tabular">{{ $change->changed_at->format('d M Y, h:i A') }}</flux:table.cell>
                    <flux:table.cell>
                        @if ($change->from_substatus)
                            <flux:badge size="sm" :color="\App\Models\Worker::STATUSES[$change->from_status]['color'] ?? 'zinc'" inset="top bottom">{{ $change->from_substatus }}</flux:badge>
                        @else
                            —
                        @endif
                    </flux:table.cell>
                    <flux:table.cell>
                        <flux:badge size="sm" :color="\App\Models\Worker::STATUSES[$change->to_status]['color'] ?? 'zinc'" inset="top bottom">{{ $change->to_substatus }}</flux:badge>
                    </flux:table.cell>
                    <flux:table.cell class="cell-wrap">{{ $change->reason }}</flux:table.cell>
                    <flux:table.cell>{{ $change->changed_by }}</flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="5">
                        <div class="table-empty">
                            <flux:heading>No status changes recorded</flux:heading>
                            <flux:text>Currently {{ $worker->substatusLabel() }} ({{ $worker->statusLabel() }}).</flux:text>
                        </div>
                    </flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>
</flux:card>

{{-- Home leave --}}
@php $leaves = $worker->leaveApplications; @endphp
<flux:card size="sm" class="table-card">
    <div class="card-header">
        <div>
            <flux:heading>Leave applications</flux:heading>
            <flux:text class="card-header-text">Home leave, with CLAB's letter for Immigration once approved.</flux:text>
        </div>

        @can('edit-module', 'labour')
            <flux:button size="sm" :href="route('labour.leave.create', ['worker' => $worker->id])" wire:navigate>Apply for leave</flux:button>
        @endcan
    </div>

    <flux:table bleed container:class="directors-table" class="table-compact">
        <flux:table.columns>
            <flux:table.column>Reference</flux:table.column>
            <flux:table.column>Reason</flux:table.column>
            <flux:table.column>Leave from</flux:table.column>
            <flux:table.column>Return by</flux:table.column>
            <flux:table.column align="end">Days</flux:table.column>
            <flux:table.column>Status</flux:table.column>
            <flux:table.column><span class="sr-only">Actions</span></flux:table.column>
        </flux:table.columns>

        <flux:table.rows>
            @forelse ($leaves as $leave)
                <flux:table.row :key="'leave-'.$leave->id" class="hover-row">
                    <flux:table.cell variant="strong">{{ $leave->reference_no }}</flux:table.cell>
                    <flux:table.cell>{{ $leave->reason }}</flux:table.cell>
                    <flux:table.cell>{{ $leave->leave_from->format('d M Y') }}</flux:table.cell>
                    <flux:table.cell>
                        <span @class(['expiry-expired' => $leave->status() === 'overdue'])>{{ $leave->return_by->format('d M Y') }}</span>
                    </flux:table.cell>
                    <flux:table.cell align="end" class="tabular">{{ $leave->days() }}</flux:table.cell>
                    <flux:table.cell>
                        <flux:badge size="sm" :color="$leave->statusColor()" inset="top bottom">{{ $leave->statusLabel() }}</flux:badge>
                    </flux:table.cell>
                    <flux:table.cell align="end">
                        @if ($leave->hasLetter())
                            <flux:button variant="ghost" size="sm" icon="printer" inset="top bottom" :href="route('leave-applications.letter', $leave)" target="_blank" aria-label="Print Immigration letter for {{ $leave->reference_no }}" />
                        @endif
                    </flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="7">
                        <div class="table-empty">
                            <flux:heading>No leave applications</flux:heading>
                            <flux:text>Home leave applied for this worker will appear here.</flux:text>
                        </div>
                    </flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>
</flux:card>

{{-- Full activity log --}}
<flux:modal name="activity-log" variant="flyout" class="activity-flyout">
    <div>
        <flux:heading size="lg">Activity</flux:heading>
        <flux:text class="card-header-text">{{ $worker->name }} · {{ $worker->passport_no }}</flux:text>
    </div>

    <flux:timeline align="start" class="activity-full">
        @foreach (array_slice($activity, 0, $activityShown) as $event)
            <flux:timeline.item>
                <flux:timeline.indicator :color="($event['alert'] ?? false) ? 'red' : null">
                    <flux:icon :name="$event['icon']" variant="micro" />
                </flux:timeline.indicator>
                <flux:timeline.content>
                    <flux:heading>{{ $event['title'] }}</flux:heading>
                    <flux:text>{{ $event['text'] }}</flux:text>
                    <flux:text size="sm" class="activity-date tabular">{{ $event['date']->format(($event['timed'] ?? false) ? 'd M Y, g:i a' : 'd M Y') }}</flux:text>
                </flux:timeline.content>
            </flux:timeline.item>
        @endforeach
    </flux:timeline>

    @if (count($activity) > $activityShown)
        <div class="flex items-center justify-between gap-3">
            <flux:text size="sm">Showing {{ $activityShown }} of {{ count($activity) }}</flux:text>
            <flux:button size="sm" wire:click="showMoreActivity">View more</flux:button>
        </div>
    @endif
</flux:modal>
