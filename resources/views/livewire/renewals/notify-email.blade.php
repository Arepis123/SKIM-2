{{-- Renewal > PLKS renewal > Notify Contractor by Email: the email written from the template (passports on hold while the
     contractor has Runaway workers, else ready), for staff to change, copy or open in their email app, with what to
     attach; and each email's template, with its variables: everyone's, or the user's own version --}}
<div class="list-page">
    @php
        $contractor = $renewal->contractor;
        $kinds = \App\Support\NotifyContractorEmail::KINDS;
    @endphp

    <x-breadcrumbs :items="[
        ['label' => 'Renewal'],
        ['label' => 'PLKS Renewal', 'href' => route('renewals.index')],
        ['label' => 'Renewal Details', 'href' => route('renewals.show', $renewal)],
        ['label' => 'Notify Contractor by Email'],
    ]" />

    <div>
        <flux:heading size="xl" level="1">Notify Contractor by Email</flux:heading>
        <div class="identity-line">
            <flux:text variant="strong">{{ $renewal->workorder_no }}</flux:text>
            <flux:text class="identity-sep" aria-hidden="true">·</flux:text>
            <flux:text variant="strong">{{ $contractor->name }}</flux:text>
        </div>
    </div>

    <flux:tab.group class="detail-tabs">
        <flux:tabs wire:model.live="tab">
            <flux:tab name="email">Email</flux:tab>
            <flux:tab name="template">Template</flux:tab>
        </flux:tabs>

        {{-- Copy and Open in email app take the email as it is in the page, changes included --}}
        <flux:tab.panel name="email" class="tab-panel">
            <div x-data="{
                copied: false,
                copy() {
                    navigator.clipboard.writeText($wire.message);
                    this.copied = true;
                    setTimeout(() => this.copied = false, 2000);
                },
                open() {
                    const to = $wire.to.split(/[\s,;]+/).filter(Boolean).map(encodeURIComponent).join(',');
                    window.location.href = 'mailto:' + to + '?subject=' + encodeURIComponent($wire.subject) + '&body=' + encodeURIComponent($wire.message);
                },
            }" class="application-form">
                <flux:card size="sm">
                    <div class="card-header">
                        <div>
                            <div class="heading-with-badge">
                                <flux:heading>Email</flux:heading>
                                <flux:badge size="sm" :color="$kind === 'hold' ? 'amber' : 'green'">{{ $kinds[$kind] }}</flux:badge>
                            </div>
                            <div class="card-header-text">
                                <flux:text inline>Written from {{ $source === 'mine' ? 'your version of the template' : 'everyone\'s template' }}. Change it as you need, then open it in your email app, or copy it into one. Attach the files below before you send it.</flux:text>
                                <x-info about="this email">
                                    <p>{{ $kind === 'hold' ? $contractor->name.' has '.$runaways.' Runaway '.str('worker')->plural($runaways).', so the passports are on hold: it collects them once their permits are cancelled.' : 'The contractor has no Runaway workers, so the passports are ready to collect. With Runaway workers, the email says the passports are on hold until their permits are cancelled.' }}</p>
                                    <p>It is written for the workers whose passport is ready.</p>
                                    <p>Your changes here are for this email only, and aren't saved: Start again writes it from the template again. To change it for every email, change the template.</p>
                                    <p>Once it's sent, record it on the renewal page with Notify contractor.</p>
                                </x-info>
                            </div>
                        </div>

                        @if ($ownForEmail)
                            <flux:select wire:model.live="source" size="sm" class="email-source" aria-label="Written from">
                                @foreach (\App\Livewire\Renewals\NotifyEmail::TEMPLATES as $key => $label)
                                    <flux:select.option :value="$key">{{ $label }}</flux:select.option>
                                @endforeach
                            </flux:select>
                        @endif
                    </div>

                    <div class="form-grid card-form">
                        <div>
                            <flux:input wire:model="to" label="To" :placeholder="$contractor->email ? null : 'No email on the contractor\'s record'" copyable />
                        </div>
                        <div class="span-2">
                            <flux:input wire:model="subject" label="Subject" copyable />
                        </div>
                        <div class="col-span-full">
                            <flux:textarea wire:model="message" label="Message" rows="auto" resize="vertical" />
                        </div>
                    </div>
                </flux:card>

                {{-- Named by passport no., as CLAB saves them (A04103260.pdf, A04103260-TP.pdf) --}}
                <flux:card size="sm">
                    <flux:heading>Attach</flux:heading>
                    <flux:text class="card-header-text">To the email, before you send it.</flux:text>
                    <div class="item-list">
                        @forelse ($renewed as $worker)
                            <div class="item-row" wire:key="attach-{{ $worker->id }}">
                                <div class="item-row-text">
                                    <flux:text variant="strong">{{ $worker->name }}</flux:text>
                                    <flux:text size="sm">ePass and TP CIDB · {{ \App\Support\NotifyContractorEmail::passportNo($worker) }}</flux:text>
                                </div>
                            </div>
                        @empty
                            <div class="item-row">
                                <flux:text>No ePass: JIM renewed none of these workers.</flux:text>
                            </div>
                        @endforelse
                        @if ($kind === 'hold')
                            <div class="item-row">
                                <div class="item-row-text">
                                    <flux:text variant="strong">Borang Bayaran Atas Talian</flux:text>
                                    <flux:text size="sm">CLAB's payment form, with its account no., for the Cancel Permit fee</flux:text>
                                </div>
                                <flux:button size="sm" variant="filled" wire:click="downloadPaymentForm">Download</flux:button>
                            </div>
                        @endif
                    </div>
                </flux:card>

                <div class="settings-actions">
                    <flux:button variant="filled" wire:click="startAgain" wire:confirm="Write the email from the template again? Your changes to it go.">Start again</flux:button>
                    <flux:button variant="filled" x-on:click="copy()">
                        <span x-text="copied ? 'Copied' : 'Copy message'">Copy message</span>
                    </flux:button>
                    <flux:button variant="primary" x-on:click="open()">Open in email app</flux:button>
                </div>
            </div>
        </flux:tab.panel>

        {{-- A variable goes where the cursor last was, in the subject or the message; in the message each one is in bold (resources/js/template-editor.js) --}}
        <flux:tab.panel name="template" class="tab-panel">
            <form wire:submit="saveTemplate" class="application-form" x-data="templateEditor(@js(array_keys(\App\Support\NotifyContractorEmail::VARIABLES)))">
                <flux:card size="sm">
                    <div class="card-header">
                        <div>
                            <flux:heading>Template</flux:heading>
                            <flux:text class="card-header-text">
                                @if ($editing === 'everyone')
                                    Every PLKS renewal's {{ $kinds[$editingKind] }} email is written from it, for everyone without a version of their own.
                                    {{ $shared['changed_by'] ? 'Last changed by '.$shared['changed_by'].' on '.\Illuminate\Support\Carbon::parse($shared['changed_at'])->format('d M Y').'.' : 'SKIM\'s own, not changed yet.' }}
                                @elseif ($own)
                                    Only you use it: your emails are written from it. Last saved on {{ \Illuminate\Support\Carbon::parse($own['changed_at'])->format('d M Y') }}.
                                @else
                                    You have no version of your own yet. Start from everyone's template below, then save it as yours: only you will use it.
                                @endif
                            </flux:text>
                        </div>

                        <div class="template-pickers">
                            <flux:select wire:model.live="editingKind" size="sm" class="email-source" aria-label="Email to change">
                                @foreach ($kinds as $key => $label)
                                    <flux:select.option :value="$key">{{ $label }}</flux:select.option>
                                @endforeach
                            </flux:select>
                            <flux:radio.group wire:model.live="editing" variant="segmented" size="sm" aria-label="Template to change">
                                <flux:radio value="everyone" label="Everyone's template" />
                                <flux:radio value="mine" label="My version" />
                            </flux:radio.group>
                        </div>
                    </div>

                    <div class="form-grid card-form">
                        <div class="span-2 template-fields" x-on:focusin="track($event)">
                            <flux:input wire:model="templateSubject" label="Subject" />
                            <div class="template-editor">
                                <flux:textarea wire:model="templateBody" x-ref="templateBody" label="Message" rows="auto" resize="vertical" spellcheck="false" />
                                <div x-ref="highlights" class="template-highlights" wire:ignore aria-hidden="true"></div>
                            </div>
                        </div>

                        <flux:field>
                            <flux:label>Variables</flux:label>
                            <flux:description>
                                Click one to put it where the cursor is. Each is filled in for the renewal.
                                <x-info about="variables">
                                    <p>A paragraph with a variable that has nothing for the renewal (a list with no workers, say) is left out, so keep each list in the paragraph that leads up to it.</p>
                                    <p>A list goes in the message only, not in the subject.</p>
                                </x-info>
                            </flux:description>
                            <div class="item-list template-variables">
                                @foreach (\App\Support\NotifyContractorEmail::VARIABLES as $variable => $meaning)
                                    <div class="item-row" wire:key="variable-{{ $loop->index }}">
                                        <flux:button size="xs" variant="filled" x-on:click="insert(@js($variable))">{{ $variable }}</flux:button>
                                        <flux:text size="sm">{{ $meaning }}</flux:text>
                                    </div>
                                @endforeach
                            </div>
                        </flux:field>
                    </div>
                </flux:card>

                <div class="settings-actions">
                    @if ($editing === 'mine' && $own)
                        <flux:button variant="filled" wire:click="deleteOwnTemplate" wire:confirm="Delete your version? Your emails are then written from everyone's template.">Delete my version</flux:button>
                    @endif
                    <flux:button variant="filled" wire:click="restoreTemplate" wire:confirm="Put SKIM's own template back in the form? It is saved only once you save it.">Restore SKIM's template</flux:button>
                    <flux:button type="submit" variant="primary">{{ $editing === 'mine' ? 'Save my version' : 'Save everyone\'s template' }}</flux:button>
                </div>
            </form>
        </flux:tab.panel>
    </flux:tab.group>
</div>
