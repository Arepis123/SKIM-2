{{-- Renewal > PLKS renewal > Renewal details: the workers, documents and payment, the status (approval chain, then JIM,
     the CIDB temporary pass, and the upload to e-CLAB or the handover at the counter), the tracking log and the application's details. --}}
<div class="list-page">
    @php
        $contractor = $renewal->contractor;
        $draft = $renewal->isDraft();
        // View only in Renewal (Super Admin > Users): the draft can't be changed, nor the renewal moved on or closed
        $editsRenewals = auth()->user()->can('edit-module', 'renewal');
        $editable = $draft && $editsRenewals;
        $sendProblem = $draft ? $renewal->sendProblem() : null;
        $steps = \App\Models\PermitRenewal::APPROVAL_STEPS;
        $stepKeys = array_keys($steps);
        $waiting = $renewal->isInApproval() ? $steps[$renewal->approval_step] ?? null : null;
        $myStep = $renewal->canActOnStep(auth()->user());
        $lastReturn = $draft ? $renewal->lastReturn() : null;
        // A return in the latest round: the renewal came back to Operation and has not been sent again yet
        $returned = $lastReturn && $lastReturn->round === $renewal->approval_round ? $lastReturn : null;
        // After the CEO's approval each worker goes on alone: the steps waiting, earliest first, and who is on hold
        $pending = $renewal->pendingSteps();
        $first = collect($pending)->first(fn ($step) => $step['workers']->isNotEmpty()) ?? $pending[0] ?? null;
        $canMarkDone = $renewal->canMarkDone(auth()->user());
        $workers = $renewal->workers;
        $expired = $workers->filter->wasExpired()->count();
        $documentsIn = count(\App\Models\PermitRenewal::REQUIRED_DOCUMENTS) - count($renewal->missingDocuments());
        $hasResult = $workers->whereNotNull('outcome')->isNotEmpty();
        // Where each worker stands, while the renewal is past the approval and not finished
        $afterApproval = $renewal->isAfterApproval();
        // Approved and nothing recorded since: the CEO's approval is still the news
        $untouched = $renewal->status === 'approved' && $workers->every(fn ($worker) => $worker->stage === 'approved' && ! $worker->hold_reason && ! $worker->outcome);
        // Who is to submit to JIM, and may be left out instead
        $canLeaveOut = $editsRenewals && $renewal->isAfterApproval() && $workers->contains('stage', 'approved');
        // " · Aung Min and Kyaw Zin", " · 5 workers", or nothing when it is every worker
        $whom = fn ($some) => $some->count() === $workers->count() ? '' : ' · '.($some->count() <= 3 ? $some->pluck('name')->join(', ', ' and ') : $some->count().' workers');
        $typeWarning = $editable ? $renewal->typeWarning() : null;
        $fromEclab = $renewal->isFromEclab();
        // Each worker's Special Pass; until a worker goes to JIM, staff apply for one if none is pending or in force
        $specialPasses = $this->specialPasses;
        $needsPass = fn ($worker) => $editsRenewals && $worker->isBeforeJim() && ! $specialPasses->get($worker->id)?->isOpen();
        $canApplyForPass = $workers->contains($needsPass);
        $hasActions = $editable || $canLeaveOut || $canApplyForPass;
    @endphp

    <x-breadcrumbs :items="[
        ['label' => 'Renewal'],
        ['label' => 'PLKS renewal', 'href' => route('renewals.index')],
        ['label' => 'Renewal details'],
    ]" />

    {{-- Header --}}
    <div class="list-header">
        <div>
            <flux:heading size="xl" level="1">PLKS renewal</flux:heading>
            <div class="identity-line">
                <flux:text variant="strong">{{ $renewal->workorder_no }}</flux:text>
                <x-tag-dots :tags="$tags" />
                <flux:text class="identity-sep" aria-hidden="true">·</flux:text>
                <flux:link :href="route('contractors.show', $contractor)" variant="ghost" wire:navigate>{{ $contractor->name }}</flux:link>
                <flux:badge size="sm">Normal workers</flux:badge>
                <flux:badge size="sm" :color="$renewal->isSpecialPass() ? 'orange' : 'zinc'">{{ $renewal->workorderTypeLabel() }}</flux:badge>
                @if ($renewal->isFromEclab())
                    <flux:badge size="sm" color="indigo" icon="globe">{{ $renewal->eclab_no }}</flux:badge>
                @endif
                <flux:badge size="sm" :color="$renewal->stageColor()">{{ $renewal->stageLabel() }}</flux:badge>
                @if ($onHold = $workers->filter->isOnHold()->count())
                    <flux:badge size="sm" color="amber" icon="clock">{{ $onHold }} on hold</flux:badge>
                @endif
                {{-- Workers with a Special Pass pending or in force, seen from any tab: opens the Workers tab --}}
                @if ($withPass = $specialPasses->filter->isOpen()->count())
                    <flux:badge as="button" size="sm" color="amber" icon="id-card-lanyard" wire:click="$set('tab', 'workers')">{{ $withPass }} with a Special Pass</flux:badge>
                @endif
                <x-done-badge :record="$renewal" />
            </div>
        </div>

        <div class="detail-actions">
            @if ($editable)
                @if ($sendProblem)
                    <flux:tooltip :content="$sendProblem">
                        <div>
                            <flux:button variant="primary" disabled>Send for approval</flux:button>
                        </div>
                    </flux:tooltip>
                @else
                    <flux:button variant="primary" wire:click="startSend">Send for approval</flux:button>
                @endif
            @elseif ($myStep)
                <flux:button wire:click="startReturn">Return to Operation</flux:button>
                <flux:button variant="primary" wire:click="startStep">{{ $waiting['action'] }}</flux:button>
            @elseif ($editsRenewals && $first && isset($first['page']))
                <flux:button variant="primary" :href="route($first['page'], $renewal)" wire:navigate>{{ $first['action'] }}</flux:button>
            @elseif ($editsRenewals && $first)
                <flux:button variant="primary" wire:click="startProgress('{{ $first['stage'] }}')">{{ $first['action'] }}</flux:button>
            @elseif ($canMarkDone)
                <flux:button variant="primary" wire:click="startMarkDone">Mark as done</flux:button>
            @endif

            <flux:dropdown position="bottom" align="end">
                <flux:button icon="ellipsis" aria-label="More actions" />
                <flux:menu>
                    <x-tag-menu model="tags" :$tags />
                    @if ($editsRenewals && $renewal->canClose())
                        <flux:menu.separator />
                        <flux:menu.item icon="archive" variant="danger" wire:click="startClose">Close renewal</flux:menu.item>
                    @endif
                </flux:menu>
            </flux:dropdown>
        </div>
    </div>

    <flux:card class="stat-strip">
        <x-stat label="Workers" icon="users" color="blue" :value="$workers->count()">
            {{ $expired ? $expired.' with the permit already expired when applied' : 'None expired when applied' }}
        </x-stat>

        <x-stat label="Date submitted" icon="calendar" color="violet" :value="$renewal->submitted_at->format('d M Y')">
            {{ $renewal->completed_at ? 'Completed '.$renewal->completed_at->format('d M Y') : (int) $renewal->submitted_at->diffInDays(today()).' '.str('day')->plural((int) $renewal->submitted_at->diffInDays(today())).' ago' }}
        </x-stat>

        <x-stat label="Required documents" icon="clipboard-check" color="teal" :value="$fromEclab ? 'Not needed' : $documentsIn.' of '.count(\App\Models\PermitRenewal::REQUIRED_DOCUMENTS)">
            {{ $renewal->receipt_no ? ($fromEclab ? 'e-CLAB payment ref. ' : 'Receipt ').$renewal->receipt_no : 'No '.lcfirst($renewal->receiptLabel()).' yet' }}
        </x-stat>

        @php
            $withJim = $workers->where('stage', 'submitted')->count();
            $lastResult = $workers->max('jim_received_at');
        @endphp
        <x-stat label="Renewed" icon="id-card" color="amber" :value="$hasResult ? $workers->where('outcome', 'renewed')->count().' of '.$workers->count() : '—'">
            {{ match (true) {
                $withJim > 0 => $withJim.' still with JIM',
                (bool) $lastResult => 'Last from JIM '.$lastResult->format('d M Y'),
                default => 'After JIM\'s result',
            } }}
        </x-stat>
    </flux:card>

    <x-callout-stack>
        {{-- Where the renewal stands --}}
        @if ($returned)
            <div class="approval-callout">
                <flux:callout color="red" icon="undo-2"
                    :heading="'Returned to Operation by '.$returned->by_name.' at “'.$returned->stepLabel().'” on '.$returned->acted_at->format('d M Y')">
                    <flux:callout.text>
                        Reason: {{ $returned->comment }}
                        <x-info about="the return">
                            <p>Put it right, then send the renewal for approval again.</p>
                        </x-info>
                    </flux:callout.text>
                </flux:callout>
            </div>
        @elseif ($waiting && $waiting['position'])
            @php
                $stepNo = array_search($renewal->approval_step, $stepKeys, true) + 1;
                $holders = \App\Models\User::inPosition($waiting['position'], \App\Models\PermitRenewal::MODULE)->orderBy('name')->pluck('name');
            @endphp
            <div @class(['approval-callout', 'is-info' => ! $myStep])>
                <flux:callout :color="$myStep ? 'sky' : 'amber'" :icon="$myStep ? 'user-check' : 'clock'"
                    :heading="($myStep ? 'Your step: ' : 'Waiting for '.$waiting['holder'].': ').$waiting['label'].' (step '.$stepNo.' of '.count($steps).')'">
                    <flux:callout.text>
                        @if ($myStep)
                            Check the application, then {{ mb_strtolower($waiting['action']) }} it.
                            <x-info about="your step">
                                <p>If something is wrong, return it to Operation with the reason.</p>
                            </x-info>
                        @elseif ($holders->isNotEmpty())
                            {{ $holders->join(', ', ' or ') }} can do this step.
                            <x-info about="this step">
                                <p>They have been notified.</p>
                            </x-info>
                        @else
                            No one holds the {{ $waiting['holder'] }} approval step yet.
                            <x-info about="this step">
                                <p>A Super Admin can do it, or give the approval step to someone in Super Admin > Users.</p>
                            </x-info>
                        @endif
                    </flux:callout.text>
                </flux:callout>
            </div>
        @elseif ($renewal->approvalRequest && ($renewal->isInApproval() || $untouched))
            {{-- The CEO's step: decided in Notifications --}}
            <x-approval-callout :request="$renewal->approvalRequest" :next="$untouched" />
        @elseif ($pending !== [])
            {{-- Each step some workers wait for (the others don't wait for them), then who is on hold --}}
            @foreach ($pending as $step)
                @if ($step['workers']->isNotEmpty())
                    <div class="approval-callout" wire:key="next-{{ $step['stage'] }}">
                        <flux:callout color="sky" :icon="$step['icon']" :heading="'Next: '.$step['action'].$whom($step['workers'])" inline>
                            <flux:callout.text>
                                {{ $step['text'] }}
                                @isset($step['info'])
                                    <x-info :about="$step['action']">
                                        @foreach ($step['info'] as $point)
                                            <p>{{ $point }}</p>
                                        @endforeach
                                    </x-info>
                                @endisset
                            </flux:callout.text>
                            @if ($editsRenewals && $step['stage'] !== $first['stage'])
                                <x-slot name="actions">
                                    @if (isset($step['page']))
                                        <flux:button size="sm" :href="route($step['page'], $renewal)" wire:navigate>{{ $step['action'] }}</flux:button>
                                    @else
                                        <flux:button size="sm" wire:click="startProgress('{{ $step['stage'] }}')">{{ $step['action'] }}</flux:button>
                                    @endif
                                </x-slot>
                            @endif
                        </flux:callout>
                    </div>
                @endif
            @endforeach
            @if (($held = $pending[0]['stage'] === 'approved' ? $pending[0]['held'] : collect())->isNotEmpty())
                @php
                    $holdDays = \App\Models\PermitRenewal::HOLD_DAYS;
                    $overdue = fn ($worker) => (bool) $worker->held_at?->lt(today()->subDays($holdDays));
                    $late = $held->filter($overdue)->count();
                    $since = fn ($worker) => $worker->holdLabel().($worker->held_at ? ' since '.$worker->held_at->format('d M Y') : '');
                @endphp
                {{-- One line: the reason (and since when, for one worker), and a follow-up once over HOLD_DAYS; each worker and what to do in Info --}}
                <div class="approval-callout" wire:key="held">
                    <flux:callout color="amber" icon="clock" :heading="'On hold'.($whom($held) ?: ' · every worker')" inline>
                        <flux:callout.text>
                            {{ $held->count() === 1 ? $since($held->first()) : $held->groupBy('hold_reason')->map(fn ($some) => $some->first()->holdLabel().' ('.$some->count().')')->join(', ') }}.
                            @if ($late)
                                {{ $held->count() === 1 ? 'Over '.$holdDays.' days' : $late.' over '.$holdDays.' days' }}: follow {{ $late === 1 ? 'it' : 'them' }} up with Immigration.
                            @endif
                            <x-info about="the workers on hold">
                                @if ($held->count() > 1)
                                    @foreach ($held as $worker)
                                        <p>{{ $worker->name }}: {{ $since($worker) }}{{ $overdue($worker) ? ', over '.$holdDays.' days' : '' }}.</p>
                                    @endforeach
                                @endif
                                <p>Follow a hold up with Immigration once it is over {{ $holdDays }} days.</p>
                                <p>Submit to JIM once Immigration let them through, or leave them out on the Workers tab.</p>
                            </x-info>
                        </flux:callout.text>
                        @if ($editsRenewals && $first['stage'] !== 'approved')
                            <x-slot name="actions">
                                <flux:button size="sm" wire:click="startProgress('approved')">Submit to JIM</flux:button>
                            </x-slot>
                        @endif
                    </flux:callout>
                </div>
            @endif
        @elseif ($renewal->status === 'completed')
            @php $handovers = $workers->pluck('handover_type')->filter()->unique(); @endphp
            <div class="approval-callout is-info">
                <flux:callout color="green" icon="circle-check" :heading="'Completed on '.$renewal->completed_at->format('d M Y')"
                    :text="$workers->where('outcome', 'renewed')->count().' of '.$workers->count().' '.str('permit')->plural($workers->count()).' renewed. '.match (true) {
                        $fromEclab => 'ePass and temporary pass uploaded to e-CLAB.',
                        $handovers->count() > 1 => 'Passports handed back, some by reverse courier.',
                        $handovers->first() === 'courier' => 'Passports sent back by reverse courier.',
                        default => 'Passports handed back at the counter.',
                    }" />
            </div>
        @elseif ($renewal->status === 'closed')
            <div class="approval-callout is-info">
                <flux:callout icon="circle-x" :heading="'Closed on '.$renewal->closed_at?->format('d M Y')" :text="'Reason: '.$renewal->close_reason" />
            </div>
        @elseif ($editable)
            <div @class(['approval-callout', 'is-info' => ! $sendProblem]) x-data="{ open: true }" x-show="open">
                @php $missingDocuments = $sendProblem && $sendProblem === $renewal->documentsProblem() ? $renewal->missingDocuments() : []; @endphp
                <flux:callout icon="pencil" color="sky" heading="Draft: check it, then send it for approval">
                    <flux:callout.text>
                        @if ($missingDocuments)
                            Tick off {{ count($missingDocuments) }} required {{ str('document')->plural(count($missingDocuments)) }} first.
                            <x-info about="the documents still to tick off">
                                @foreach ($missingDocuments as $document)
                                    <p>{{ $document }}</p>
                                @endforeach
                            </x-info>
                        @elseif ($sendProblem)
                            {{ $sendProblem }}
                        @else
                            Workers can still be changed.
                            <x-info about="changing the workers">
                                <p>Take a worker out, or change their new passport or permit date.</p>
                            </x-info>
                        @endif
                    </flux:callout.text>
                    <x-slot name="controls">
                        <flux:button size="sm" variant="ghost" icon="x" aria-label="Close" x-on:click="open = false" />
                    </x-slot>
                </flux:callout>
            </div>
        @endif

        {{-- Once it has ended: marked as done for audit, or to mark --}}
        <x-done-callout :record="$renewal" what="renewal" />

        {{-- The draft's workorder type doesn't fit its workers' last permit dates: a warning, staff decide --}}
        @if ($typeWarning)
            <div class="approval-callout">
                <flux:callout color="amber" icon="triangle-exclamation-point" :heading="'Check the workorder type: '.$renewal->workorderTypeLabel()" :text="$typeWarning" inline>
                    <x-slot name="actions">
                        <flux:button size="sm" wire:click="$set('tab', 'details')">Change it</flux:button>
                    </x-slot>
                </flux:callout>
            </div>
        @endif
    </x-callout-stack>

    {{-- Tabs --}}
    <flux:tab.group class="detail-tabs">
        <flux:tabs wire:model.live="tab" scrollable>
            <flux:tab name="details">Details</flux:tab>
            <flux:tab name="workers">Workers</flux:tab>
            <flux:tab name="log">
                Tracking log
                @if ($open = $renewal->logs->filter->isOpen()->count())
                    <flux:badge size="sm" color="amber" class="tab-count">{{ $open }}</flux:badge>
                @endif
            </flux:tab>
            <flux:tab name="approval">Approval</flux:tab>
            <flux:tab name="documents">
                Documents &amp; payment
                @if ($renewal->missingDocuments() !== [] || ! $renewal->receipt_no)
                    <flux:badge size="sm" color="amber" class="tab-count">!</flux:badge>
                @endif
            </flux:tab>
        </flux:tabs>

        {{-- The workers (the legacy "List of FCL") --}}
        <flux:tab.panel name="workers" class="tab-panel">
            <flux:card size="sm" class="table-card">
                <div class="card-header">
                    <div>
                        <flux:heading>Workers</flux:heading>
                        <flux:text class="card-header-text">
                            {{ $workers->count() }} {{ str('worker')->plural($workers->count()) }}. Each new permit runs a year from the last one unless changed.@if ($afterApproval) Since the approval each worker goes on alone: a worker Immigration hold up waits on hold, and the others don't wait.@endif
                        </flux:text>
                    </div>
                </div>

                <flux:table bleed container:class="directors-table" class="table-compact">
                    <flux:table.columns>
                        <flux:table.column align="end">No.</flux:table.column>
                        <flux:table.column>Worker</flux:table.column>
                        {{-- Where each worker stands comes first, while the renewal is past the approval --}}
                        @if ($afterApproval)
                            <flux:table.column>Progress</flux:table.column>
                        @endif
                        @if ($hasResult)
                            <flux:table.column>JIM result</flux:table.column>
                        @endif
                        <flux:table.column>Passport no.</flux:table.column>
                        <flux:table.column>New passport no.</flux:table.column>
                        <flux:table.column>Date of birth</flux:table.column>
                        <flux:table.column>Nationality</flux:table.column>
                        <flux:table.column>Next of kin</flux:table.column>
                        <flux:table.column>Last permit date</flux:table.column>
                        <flux:table.column>New permit date</flux:table.column>
                        <flux:table.column align="end">Year of renewal</flux:table.column>
                        @if ($hasActions)
                            <flux:table.column sticky class="sticky-col"><span class="sr-only">Actions</span></flux:table.column>
                        @endif
                    </flux:table.columns>

                    <flux:table.rows>
                        @forelse ($workers as $worker)
                            <flux:table.row :key="'w-'.$worker->id" class="hover-row">
                                <flux:table.cell align="end" class="tabular">{{ $loop->iteration }}</flux:table.cell>
                                <flux:table.cell variant="strong">
                                    @if ($worker->labourWorker)
                                        <flux:link :href="route('labour.workers.show', $worker->labourWorker)" wire:navigate>{{ $worker->name }}</flux:link>
                                    @else
                                        {{ $worker->name }}
                                    @endif
                                    {{-- Their Special Pass, so it isn't missed: opens the application in the contractor's Special Pass tab --}}
                                    @if ($pass = $specialPasses->get($worker->id))
                                        <a href="{{ route('contractors.show', [$contractor, 'application' => $pass->application_id]) }}" wire:navigate class="special-pass-link" title="{{ $pass->application->reference_no }}">
                                            <flux:badge size="sm" :color="$pass->statusColor()" icon="id-card-lanyard">Special Pass · {{ $pass->statusLabel() }}</flux:badge>
                                        </a>
                                    @endif
                                </flux:table.cell>
                                @if ($afterApproval)
                                    <flux:table.cell class="cell-wrap">
                                        @if ($worker->stage)
                                            <flux:badge size="sm" :color="$worker->progressColor()" :inset="$worker->progressDetail() ? null : 'top bottom'">{{ $worker->progressLabel() }}</flux:badge>
                                            @if ($detail = $worker->progressDetail())
                                                <flux:text size="sm">{{ $detail }}</flux:text>
                                            @endif
                                        @else
                                            —
                                        @endif
                                    </flux:table.cell>
                                @endif
                                @if ($hasResult)
                                    <flux:table.cell class="cell-wrap">
                                        @if ($worker->outcome)
                                            <flux:badge size="sm" :color="$worker->outcomeColor()" inset="top bottom">{{ $worker->outcomeLabel() }}</flux:badge>
                                        @else
                                            —
                                        @endif
                                        @if ($worker->outcome_note)
                                            <flux:text size="sm">{{ $worker->outcome_note }}</flux:text>
                                        @endif
                                    </flux:table.cell>
                                @endif
                                <flux:table.cell>{{ $worker->passport_no }}</flux:table.cell>
                                <flux:table.cell>
                                    {{ $worker->new_passport_no ?? '—' }}
                                    @if ($worker->new_passport_expires_at)
                                        <flux:text size="sm">Until {{ $worker->new_passport_expires_at->format('d M Y') }}</flux:text>
                                    @endif
                                </flux:table.cell>
                                <flux:table.cell>{{ $worker->date_of_birth?->format('d M Y') ?? '—' }}</flux:table.cell>
                                <flux:table.cell>{{ $worker->nationality }}</flux:table.cell>
                                <flux:table.cell>
                                    {{ $worker->next_of_kin_name ?? '—' }}
                                    @if ($worker->next_of_kin_relationship)
                                        <flux:text size="sm">{{ $worker->next_of_kin_relationship }}</flux:text>
                                    @endif
                                </flux:table.cell>
                                <flux:table.cell>
                                    <span @class(['tabular', 'expiry-expired' => $worker->wasExpired()])>{{ $worker->permit_expires_at?->format('d M Y') ?? 'Not on record' }}</span>
                                </flux:table.cell>
                                <flux:table.cell class="tabular">{{ $worker->new_permit_expires_at->format('d M Y') }}</flux:table.cell>
                                <flux:table.cell align="end" class="tabular">{{ $worker->renewal_year ?? '—' }}</flux:table.cell>
                                @if ($hasActions)
                                    <flux:table.cell sticky align="end" class="sticky-col">
                                        <div class="flex justify-end gap-1">
                                            @if ($needsPass($worker))
                                                <flux:tooltip content="Apply for a Special Pass">
                                                    <flux:button variant="ghost" size="sm" icon="id-card-lanyard" inset="top bottom" wire:click="startSpecialPass({{ $worker->id }})" aria-label="Apply for a Special Pass for {{ $worker->name }}" />
                                                </flux:tooltip>
                                            @endif
                                            @if ($editable)
                                                <flux:button variant="ghost" size="sm" icon="pencil" inset="top bottom" wire:click="editWorker({{ $worker->id }})" aria-label="Change {{ $worker->name }}" />
                                                <flux:button variant="ghost" size="sm" icon="user-minus" inset="top bottom" wire:click="confirmRemove({{ $worker->id }})" aria-label="Take {{ $worker->name }} out" />
                                            @elseif ($canLeaveOut && $worker->stage === 'approved')
                                                <flux:tooltip content="Leave out: not submitted to JIM">
                                                    <flux:button variant="ghost" size="sm" icon="user-minus" inset="top bottom" wire:click="confirmRemove({{ $worker->id }})" aria-label="Leave {{ $worker->name }} out" />
                                                </flux:tooltip>
                                            @endif
                                        </div>
                                    </flux:table.cell>
                                @endif
                            </flux:table.row>
                        @empty
                            <flux:table.row>
                                <flux:table.cell :colspan="10 + ($hasResult ? 1 : 0) + ($afterApproval ? 1 : 0) + ($hasActions ? 1 : 0)">
                                    <div class="table-empty">
                                        <flux:heading>No workers in this renewal</flux:heading>
                                        <flux:text>{{ $editable ? 'Close this draft and start a new renewal with the workers due.' : 'The workers in this renewal will appear here.' }}</flux:text>
                                    </div>
                                </flux:table.cell>
                            </flux:table.row>
                        @endforelse
                    </flux:table.rows>
                </flux:table>
            </flux:card>
        </flux:tab.panel>

        {{-- Required documents (picking the date received ticks one off; none from e-CLAB) and the payment, as on the legacy renewal workorder --}}
        <flux:tab.panel name="documents" class="tab-panel">
            {{-- Both cards alike: what is needed and a badge for where it stands, then a row per item (item-list) --}}
            @php
                $documentCount = count(\App\Models\PermitRenewal::REQUIRED_DOCUMENTS);
                $covered = $renewal->fees ?? [];
            @endphp
            <div class="grid gap-4 lg:grid-cols-2">
                <flux:card size="sm">
                    <div class="card-header">
                        <div>
                            <flux:heading>Required documents</flux:heading>
                            <flux:text class="card-header-text">
                                {{ match (true) {
                                    $fromEclab => 'The application came from e-CLAB ('.$renewal->eclab_no.'), so the contractor brings nothing to the counter.',
                                    $editable => 'Pick the date each was received to tick it off; clear the date to undo. All are needed before sending for approval.',
                                    default => 'As received with the application.',
                                } }}
                            </flux:text>
                        </div>
                        @if ($fromEclab)
                            <flux:badge size="sm">Not needed</flux:badge>
                        @else
                            <flux:badge size="sm" :color="$documentsIn === $documentCount ? 'green' : 'zinc'">{{ $documentsIn }} of {{ $documentCount }} received</flux:badge>
                        @endif
                    </div>

                    @unless ($fromEclab)
                        <div class="item-list">
                            @foreach (\App\Models\PermitRenewal::REQUIRED_DOCUMENTS as $key => $label)
                                @php $got = $renewal->documentReceived($key); @endphp
                                <div class="item-row" wire:key="required-{{ $key }}">
                                    <div class="item-row-text">
                                        <flux:text variant="strong">{{ $loop->iteration }}. {{ $label }}</flux:text>
                                        @if ($got)
                                            <div class="item-row-badge">
                                                <flux:badge size="sm" color="green">Received by {{ $got['by'] }}</flux:badge>
                                            </div>
                                        @endif
                                    </div>
                                    <div class="item-row-value">
                                        @if ($editable)
                                            <flux:date-picker wire:model.live="received.{{ $key }}" size="sm" placeholder="Not received" :max="today()->toDateString()" clearable aria-label="Date received: {{ $label }}" />
                                            <flux:error name="received.{{ $key }}" />
                                        @else
                                            <flux:text>{{ $got ? \Illuminate\Support\Carbon::parse($got['on'])->format('d M Y') : 'Not received' }}</flux:text>
                                        @endif
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @endunless
                </flux:card>

                <flux:card size="sm">
                    <div class="card-header">
                        <div>
                            <flux:heading>Payment</flux:heading>
                            <flux:text class="card-header-text">
                                {{ match (true) {
                                    $fromEclab => 'Paid in e-CLAB, which sends only the payment\'s ref. no.',
                                    $editable => 'Key in the official receipt no. and tick the fees it covers. The receipt no. is needed before sending for approval.',
                                    default => 'As paid with the application.',
                                } }}
                            </flux:text>
                        </div>
                        <flux:badge size="sm" :color="$renewal->receipt_no ? 'green' : 'zinc'">{{ $renewal->receipt_no ? 'Paid' : ($fromEclab ? 'No ref. no. yet' : 'No receipt no. yet') }}</flux:badge>
                    </div>

                    <div class="item-list">
                        <div class="item-row">
                            <div class="item-row-text">
                                <flux:text variant="strong">{{ $renewal->receiptLabel() }}</flux:text>
                            </div>
                            <div class="item-row-value">
                                @if ($editable)
                                    <flux:input wire:model.live.blur="receiptNo" size="sm" :placeholder="$fromEclab ? 'e.g. OR-L-123456-1234' : 'e.g. OR100001-KL'" :aria-label="$renewal->receiptLabel()" />
                                    <flux:error name="receiptNo" />
                                @else
                                    <flux:text>{{ $renewal->receipt_no ?? '—' }}</flux:text>
                                @endif
                            </div>
                        </div>

                        {{-- The fees the official receipt covers: e-CLAB sends none --}}
                        @unless ($fromEclab)
                            @if ($editable)
                                <flux:checkbox.group wire:model.live="fees">
                                    <div class="item-row">
                                        <div class="item-row-text">
                                            <flux:text variant="strong">The receipt covers</flux:text>
                                        </div>
                                        <div class="item-row-value flex justify-end">
                                            <div class="w-24"><flux:checkbox.all label="Tick all" /></div>
                                        </div>
                                    </div>
                                    @foreach (\App\Models\PermitRenewal::FEES as $key => $fee)
                                        <div class="item-row" wire:key="fee-{{ $key }}">
                                            <div class="item-row-text">
                                                <flux:text variant="strong">{{ $fee['label'] }}</flux:text>
                                                <flux:text size="sm">{{ $fee['description'] }}</flux:text>
                                            </div>
                                            <div class="item-row-value flex justify-end">
                                                <div class="w-24"><flux:checkbox :value="$key" label="Covered" /></div>
                                            </div>
                                        </div>
                                    @endforeach
                                </flux:checkbox.group>
                            @else
                                @foreach (\App\Models\PermitRenewal::FEES as $key => $fee)
                                    <div class="item-row" wire:key="fee-{{ $key }}">
                                        <div class="item-row-text">
                                            <flux:text variant="strong">{{ $fee['label'] }}</flux:text>
                                            <flux:text size="sm">{{ $fee['description'] }}</flux:text>
                                        </div>
                                        <div class="item-row-value">
                                            <flux:text>{{ in_array($key, $covered, true) ? 'Covered' : 'Not covered' }}</flux:text>
                                        </div>
                                    </div>
                                @endforeach
                            @endif
                        @endunless
                    </div>
                </flux:card>
            </div>
        </flux:tab.panel>

        {{-- Approval: the approval chain in this round, then what happened after the CEO's approval --}}
        <flux:tab.panel name="approval" class="tab-panel">
            @php
                $round = $renewal->roundSteps();
                $earlierReturns = $renewal->approvalSteps->where('outcome', 'returned')->where('round', '<', $renewal->approval_round);
                // After the CEO's approval, each step for the workers it is for (renewed: only those JIM renewed, or may yet):
                // when it was done for them, by whom, and what was noted. Each worker goes on alone, so a step can be part done.
                $toJim = $workers->where('outcome', '!=', 'not_submitted');
                $renewed = $workers->whereNotIn('outcome', ['not_renewed', 'not_submitted']);
                $notes = fn ($some, $note) => $some->map($note)->filter()->unique()->join('; ') ?: null;
                $after = [
                    ['label' => 'Submitted to JIM', 'for' => $toJim, 'on' => 'jim_submitted_at', 'by' => 'jim_submitted_by', 'stage' => 'approved',
                        'note' => fn ($done) => $notes($done, fn ($w) => $w->jim_submission_note)],
                    ['label' => 'Received from JIM', 'for' => $toJim, 'on' => 'jim_received_at', 'by' => 'jim_received_by', 'stage' => 'submitted',
                        'note' => fn ($done) => $notes($done, fn ($w) => $w->jim_ref_no ? 'Ref. no. '.$w->jim_ref_no : null)],
                    ['label' => 'CIDB temporary pass (TP CIDB) received', 'for' => $renewed, 'on' => 'tp_received_at', 'by' => 'tp_received_by', 'stage' => 'jim_received',
                        'note' => fn ($done) => null],
                    ...($fromEclab ? [
                        ['label' => 'ePass and TP uploaded to e-CLAB', 'for' => $renewed, 'on' => 'completed_at', 'by' => 'completed_by', 'stage' => 'tp_received',
                            'note' => fn ($done) => $done->isNotEmpty() ? $renewal->eclab_no : null],
                    ] : [
                        ['label' => 'Contractor told', 'for' => $workers, 'on' => 'contractor_told_at', 'by' => 'contractor_told_by', 'stage' => 'tp_received',
                            'note' => fn ($done) => $notes($done, fn ($w) => $w->toldViaLabel())],
                        ['label' => 'Handed over', 'for' => $workers, 'on' => 'completed_at', 'by' => 'completed_by', 'stage' => 'contractor_told',
                            'note' => fn ($done) => $notes($done, fn ($w) => $w->handoverTypeLabel() ? $w->handoverTypeLabel().($w->courier_tracking_no ? ' · '.$w->courier_tracking_no : '') : null)],
                    ]),
                ];
            @endphp
            <flux:card size="sm" class="table-card">
                <div class="card-header">
                    <div>
                        <flux:heading>Approval</flux:heading>
                        <flux:text class="card-header-text">
                            {{ $renewal->approval_round > 1 ? 'Round '.$renewal->approval_round.'. ' : '' }}{{ $renewal->approval_round === 0 ? 'Not sent for approval yet. ' : '' }}The steps are done in this order; any approval step can return the renewal to Operation.
                        </flux:text>
                    </div>
                </div>

                <flux:table bleed container:class="directors-table" class="table-compact">
                    <flux:table.columns>
                        <flux:table.column>Step</flux:table.column>
                        <flux:table.column>Status</flux:table.column>
                        <flux:table.column>Processed by</flux:table.column>
                        <flux:table.column>Date</flux:table.column>
                        <flux:table.column>Comment</flux:table.column>
                    </flux:table.columns>

                    <flux:table.rows>
                        @foreach ($steps as $key => $step)
                            @php
                                $record = $round->get($key);
                                [$label, $color] = match (true) {
                                    $record?->isReturned() => ['Returned', 'red'],
                                    (bool) $record => ['Done', 'green'],
                                    $renewal->approval_step === $key && $renewal->isInApproval() => ['Waiting', 'amber'],
                                    default => ['Not yet', 'zinc'],
                                };
                            @endphp
                            <flux:table.row :key="'step-'.$key">
                                <flux:table.cell variant="strong">{{ $loop->iteration }}. {{ $step['label'] }}</flux:table.cell>
                                <flux:table.cell>
                                    <flux:badge size="sm" :color="$color" inset="top bottom">{{ $label }}</flux:badge>
                                </flux:table.cell>
                                <flux:table.cell>{{ $record?->by_name ?? ($label === 'Waiting' ? ucfirst($step['holder']) : '—') }}</flux:table.cell>
                                <flux:table.cell class="tabular">{{ $record?->acted_at->format('d M Y, g:i a') ?? '—' }}</flux:table.cell>
                                <flux:table.cell class="cell-wrap">{{ $record?->comment ?? '—' }}</flux:table.cell>
                            </flux:table.row>
                        @endforeach

                        @foreach ($after as $row)
                            @php
                                $done = $row['for']->filter(fn ($w) => $w->{$row['on']} !== null);
                                $firstOn = $done->min($row['on']);
                                $lastOn = $done->max($row['on']);
                                [$label, $color] = match (true) {
                                    $row['for']->isEmpty() && $afterApproval => ['Not needed', 'zinc'],
                                    $done->isNotEmpty() && $done->count() === $row['for']->count() => ['Done', 'green'],
                                    $done->isNotEmpty() => [$done->count().' of '.$row['for']->count().' done', 'sky'],
                                    $row['for']->contains('stage', $row['stage']) => ['Next', 'sky'],
                                    default => ['Not yet', 'zinc'],
                                };
                            @endphp
                            <flux:table.row :key="'after-'.$loop->index">
                                <flux:table.cell variant="strong">{{ count($steps) + $loop->iteration }}. {{ $row['label'] }}</flux:table.cell>
                                <flux:table.cell>
                                    <flux:badge size="sm" :color="$color" inset="top bottom">{{ $label }}</flux:badge>
                                </flux:table.cell>
                                <flux:table.cell>{{ $done->pluck($row['by'])->filter()->unique()->join(', ') ?: '—' }}</flux:table.cell>
                                <flux:table.cell class="tabular">
                                    {{ match (true) {
                                        ! $firstOn => '—',
                                        $firstOn->isSameDay($lastOn) => $firstOn->format('d M Y'),
                                        default => $firstOn->format('d M').' – '.$lastOn->format('d M Y'),
                                    } }}
                                </flux:table.cell>
                                <flux:table.cell class="cell-wrap">{{ $row['note']($done) ?? '—' }}</flux:table.cell>
                            </flux:table.row>
                        @endforeach
                    </flux:table.rows>
                </flux:table>
            </flux:card>

            @foreach ($earlierReturns as $return)
                <flux:callout icon="undo-2" wire:key="return-{{ $return->id }}"
                    :heading="'Round '.$return->round.': returned by '.$return->by_name.' at “'.$return->stepLabel().'” on '.$return->acted_at->format('d M Y')"
                    :text="'Reason: '.$return->comment" />
            @endforeach
        </flux:tab.panel>

        {{-- What happened to the renewal, and notes to follow up --}}
        <flux:tab.panel name="log" class="tab-panel">
            @include('livewire.vdr.partials.tracking-log', ['logs' => $renewal->logs, 'what' => 'renewal', 'locked' => $renewal->isDone()])
        </flux:tab.panel>

        {{-- The application, who sent it, and the contractor --}}
        <flux:tab.panel name="details" class="tab-panel">
            <div class="grid gap-4">
                <flux:card size="sm">
                    <flux:heading>Application</flux:heading>
                    <div>
                        <div>
                            <flux:text>Workorder no.</flux:text>
                            <flux:heading>{{ $renewal->workorder_no }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>Workorder type</flux:text>
                            @if ($editable)
                                <flux:select wire:model.live="workorderType" variant="listbox" size="sm" aria-label="Workorder type">
                                    @foreach (\App\Models\PermitRenewal::WORKORDER_TYPES as $key => $label)
                                        <flux:select.option :value="$key">{{ $label }}</flux:select.option>
                                    @endforeach
                                </flux:select>
                                <flux:error name="workorderType" />
                            @else
                                <flux:heading>{{ $renewal->workorderTypeLabel() }}</flux:heading>
                            @endif
                        </div>
                        <div>
                            <flux:text>Received from</flux:text>
                            <flux:heading>{{ $renewal->isFromEclab() ? 'e-CLAB, through its API' : 'Counter' }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>eCLAB no.</flux:text>
                            <flux:heading>{{ $renewal->eclab_no ?? '—' }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>Date submitted</flux:text>
                            <flux:heading>{{ $renewal->submitted_at->format('d M Y') }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>CLAB branch</flux:text>
                            <flux:heading>{{ $renewal->branchLabel() }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>Attending officer</flux:text>
                            <flux:heading>{{ $renewal->attending_officer ?? '—' }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>Person in charge (CLAB)</flux:text>
                            <flux:heading>{{ $renewal->person_in_charge ?? '—' }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>Keyed in by</flux:text>
                            <flux:heading>{{ $renewal->created_by }} · {{ $renewal->created_at->format('d M Y') }}</flux:heading>
                        </div>
                        @if ($renewal->closed_at)
                            <div class="sm:col-span-2">
                                <flux:text>Closed</flux:text>
                                <flux:heading>{{ $renewal->closed_at->format('d M Y') }} · {{ $renewal->close_reason }}</flux:heading>
                            </div>
                        @endif
                    </div>
                </flux:card>

                <flux:card size="sm">
                    <flux:heading>Sender</flux:heading>
                    <div>
                        <div>
                            <flux:text>Name</flux:text>
                            <flux:heading>{{ $renewal->sender_name }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>IC no.</flux:text>
                            <flux:heading>{{ $renewal->sender_ic_no ?? '—' }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>Phone</flux:text>
                            <flux:heading>{{ $renewal->sender_phone }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>Email</flux:text>
                            <flux:heading>{{ $renewal->sender_email ?? '—' }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>Contractor</flux:text>
                            <flux:heading>{{ $contractor->name }}</flux:heading>
                        </div>
                        <div>
                            <flux:text>CLAB ID · CIDB grade</flux:text>
                            <flux:heading>{{ $contractor->clab_id }} · {{ $contractor->cidb_grade }}</flux:heading>
                        </div>
                    </div>
                </flux:card>
            </div>
        </flux:tab.panel>
    </flux:tab.group>

    {{-- Draft: send for approval --}}
    <flux:modal name="renewal-send" class="save-view-modal">
        @if ($editable && ! $sendProblem)
            <form wire:submit="sendForApproval" class="modal-form">
                <div>
                    <flux:heading size="lg">Send renewal {{ $renewal->workorder_no }} for approval?</flux:heading>
                    <flux:text class="card-header-text">
                        It goes to Operation first, then Finance, HOU Operation and the CEO in turn. Its {{ $workers->count() }} {{ str('worker')->plural($workers->count()) }} can no longer be changed unless a step returns it.
                    </flux:text>
                </div>

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="filled">Cancel</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="primary">Send for approval</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>

    {{-- In approval: the waiting step, done by whoever holds it --}}
    <flux:modal name="renewal-step" class="save-view-modal">
        @if ($myStep)
            @php $stepAfter = $stepKeys[array_search($renewal->approval_step, $stepKeys, true) + 1] ?? null; @endphp
            <form wire:submit="completeStep" class="modal-form">
                <div>
                    <flux:heading size="lg">{{ $waiting['label'] }}</flux:heading>
                    <flux:text class="card-header-text">
                        {{ $stepAfter === 'ceo_approved' ? "Then it goes to the CEO for approval." : 'Then it goes to '.$steps[$stepAfter]['holder'].' for the next step.' }}
                    </flux:text>
                </div>

                <flux:textarea wire:model="stepComment" label="Comment" badge="Optional" rows="2" placeholder="e.g. Documents complete. Receipt checked." />

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="filled">Cancel</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="primary">{{ $waiting['action'] }}</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>

    {{-- In approval: send it back to Operation with the reason --}}
    <flux:modal name="renewal-return" class="save-view-modal">
        @if ($myStep)
            <form wire:submit="returnToOperation" class="modal-form">
                <div>
                    <flux:heading size="lg">Return renewal {{ $renewal->workorder_no }} to Operation?</flux:heading>
                    <flux:text class="card-header-text">It becomes a draft again. Once Operation have put it right, it is sent for approval again, from the first step.</flux:text>
                </div>

                <flux:textarea wire:model="returnReason" label="Reason" rows="2" placeholder="e.g. The FOMEMA slip for one worker is missing." />

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="filled">Cancel</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="danger">Return to Operation</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>

    {{-- Draft: a worker's new passport and the permit date applied for --}}
    <flux:modal name="renewal-edit-worker" class="save-view-modal">
        @if ($editable && $editing)
            <form wire:submit="saveWorker" class="modal-form">
                <div>
                    <flux:heading size="lg">{{ $editing->name }}</flux:heading>
                    <flux:text class="card-header-text">Passport {{ $editing->passport_no }}. A new passport is saved on the worker's record once JIM renew the permit.</flux:text>
                </div>

                <flux:input wire:model="newPassportNo" label="New passport no." badge="If they brought one" />
                <flux:date-picker wire:model="newPassportExpiry" label="New passport expiry" :min="today()->addDay()->toDateString()" clearable />
                <flux:date-picker wire:model="lastPermitDate" label="Last permit date" description="As in the passport." />
                <flux:date-picker wire:model="newPermitDate" label="New permit date" description="Usually a year from the last permit date." />

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="filled">Cancel</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="primary">Save</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>

    {{-- Draft: take a worker out. After the approval: leave out a worker still to submit to JIM, with why --}}
    <flux:modal name="renewal-remove-worker" class="save-view-modal">
        @if ($editing && ($editable || ($canLeaveOut && $editing->stage === 'approved')))
            <form wire:submit="removeWorker" class="modal-form">
                <div>
                    @if ($editable)
                        <flux:heading size="lg">Take {{ $editing->name }} out of renewal {{ $renewal->workorder_no }}?</flux:heading>
                        <flux:text class="card-header-text">Give the passport back to the sender. The worker can be in another renewal.</flux:text>
                    @else
                        <flux:heading size="lg">Leave {{ $editing->name }} out of renewal {{ $renewal->workorder_no }}?</flux:heading>
                        <flux:text class="card-header-text">
                            They won't be submitted to JIM, so their permit is not renewed here.{{ $fromEclab ? '' : ' Their passport goes back to the contractor with the others.' }}
                        </flux:text>
                    @endif
                </div>

                @unless ($editable)
                    <flux:textarea wire:model="actionReason" label="Reason" rows="2"
                        :placeholder="$editing->isOnHold() ? 'e.g. '.$editing->holdLabel().': Immigration would not clear them.' : 'e.g. The contractor withdrew this worker.'" />
                @endunless

                {{-- Still Renewal In-Progress: staff choose the status from now, seeing the permit and passport dates --}}
                @if ($editing->needsStatusChoice())
                    @php $statusGroups = \App\Support\OptionLists::groups('substatuses'); @endphp
                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <flux:text>Permit expiry</flux:text>
                            <x-expiry-date :date="$editing->permit_expires_at" field />
                        </div>
                        <div>
                            <flux:text>Passport expiry</flux:text>
                            <x-expiry-date :date="$editing->passportExpiry()" field />
                        </div>
                    </div>

                    <flux:select wire:model.live="substatusAfter" variant="listbox" searchable label="Substatus from now" placeholder="Choose a substatus"
                        :description="'They are Renewal In-Progress.'.($editing->substatus_before ? ' Before the renewal: '.\App\Models\Worker::STATUSES[$editing->status_before]['label'].' · '.$editing->substatus_before.'.' : '')">
                        @foreach ($editing->substatusChoices() as $option)
                            <flux:select.option :value="$option">{{ $option }} ({{ \App\Models\Worker::STATUSES[$statusGroups[$option] ?? 'active']['label'] }})</flux:select.option>
                        @endforeach
                    </flux:select>

                    <flux:select wire:model="statusAfter" label="Status from now" description="Follows the substatus. Change it if needed.">
                        @foreach (\App\Models\Worker::STATUSES as $key => $status)
                            <flux:select.option :value="$key">{{ $status['label'] }}</flux:select.option>
                        @endforeach
                    </flux:select>
                @endif

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="filled">Keep worker</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="danger">{{ $editable ? 'Take out' : 'Leave out' }}</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>

    {{-- A worker found to need a Special Pass, until they go to JIM: applied for here, and sent to the CEO --}}
    <flux:modal name="renewal-special-pass" class="save-view-modal">
        @if ($editing && $editsRenewals && $editing->isBeforeJim())
            <form wire:submit="applyForSpecialPass" class="modal-form">
                <div>
                    <flux:heading size="lg">Apply for a Special Pass</flux:heading>
                    <div class="card-header-text">
                        <flux:text inline>For {{ $editing->name }}. It goes to the CEO for approval.</flux:text>
                        <x-info about="the Special Pass application">
                            <p>Saved in the contractor's Special Pass tab, like an application made there, and shown on this worker here.</p>
                            <p>The CEO decides it in Notifications. Once approved, the pass is issued, valid for {{ \App\Models\SpecialPassApplication::VALID_DAYS }} days.</p>
                        </x-info>
                    </div>
                </div>

                <flux:field>
                    <flux:label>Reason</flux:label>
                    <flux:autocomplete wire:model="specialPassReason" placeholder="Choose or type a reason">
                        @foreach (\App\Support\OptionLists::values('special-pass-reasons') as $option)
                            <flux:autocomplete.item>{{ $option }}</flux:autocomplete.item>
                        @endforeach
                    </flux:autocomplete>
                    <flux:error name="specialPassReason" />
                </flux:field>
                <flux:date-picker wire:model="actionDate" label="Application date" :max="today()->toDateString()" />

                <div class="modal-actions">
                    <flux:modal.close>
                        <flux:button variant="filled">Cancel</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="primary">Send to the CEO</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>

    @include('livewire.renewals.partials.progress-modals')
    <x-done-modals :record="$renewal" what="renewal" locks="no more changes or tracking log notes" placeholder="e.g. Missing note added to the tracking log." />
</div>
