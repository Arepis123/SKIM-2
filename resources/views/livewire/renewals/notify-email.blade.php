{{-- Renewal > PLKS renewal > Notify Contractor by Email: the email written from the template (passports on hold while the
     contractor has Runaway workers, else ready), for staff to change, with each worker's ePass and TP CIDB, then sent by
     SKIM; and each email's template, with its variables: everyone's, or the user's own version --}}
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

        {{-- Copy message and Open in email app take the email as it is in the page, changes included --}}
        <flux:tab.panel name="email" class="tab-panel">
            <div x-data="{
                copy() {
                    navigator.clipboard.writeText($wire.message);
                    $flux.toast({ variant: 'success', text: 'Message copied.' });
                },
                open() {
                    const addresses = (typed) => typed.split(/[\s,;]+/).filter(Boolean).map(encodeURIComponent).join(',');
                    const cc = addresses($wire.cc);
                    window.location.href = 'mailto:' + addresses($wire.to) + '?' + (cc ? 'cc=' + cc + '&' : '') + 'subject=' + encodeURIComponent($wire.subject) + '&body=' + encodeURIComponent($wire.message);
                },
            }" class="application-form">
                @if ($mailProblem)
                    <flux:callout color="amber" icon="triangle-exclamation-point" :heading="$canSend ? 'Emails don\'t go out from here yet' : 'SKIM can\'t send emails yet'"
                        :text="$mailProblem.'. '.($canSend ? 'You can try it: SKIM records it as sent, but nobody gets it.' : 'Until it is set, send it from your own email app, then record it in Notify contractor.')" />
                @endif
                @error('send')
                    <flux:callout color="red" icon="circle-x" :heading="$message" />
                @enderror

                <flux:card size="sm">
                    <div class="card-header">
                        <div>
                            <div class="heading-with-badge">
                                <flux:heading>Email</flux:heading>
                                <flux:badge size="sm" :color="$kind === 'hold' ? 'amber' : 'green'">{{ $kinds[$kind] }}</flux:badge>
                                @if ($againId)
                                    <flux:badge size="sm">Send again</flux:badge>
                                @endif
                            </div>
                            <div class="card-header-text">
                                <flux:text inline>{{ $againId ? 'As it was sent before.' : 'Written from '.($source === 'mine' ? 'your version of the template' : 'everyone\'s template').' for '.$this->workers->count().' '.str('worker')->plural($this->workers->count()).'.' }} Change it as you need. Replies go to you, at {{ auth()->user()->email }}.</flux:text>
                                <x-info about="this email">
                                    <p>{{ $kind === 'hold' ? $contractor->name.' has '.$runaways.' Runaway '.str('worker')->plural($runaways).', so the passports are on hold: it collects them once their permits are cancelled.' : 'The contractor has no Runaway workers, so the passports are ready to collect. With Runaway workers, the email says the passports are on hold until their permits are cancelled.' }}</p>
                                    <p>Your changes here are for this email only: Start again writes it from the template again. To change it for every email, change the template.</p>
                                    <p>It comes from SKIM's address, {{ config('mail.from.address') }}. One that can't be delivered comes back there, not to SKIM.</p>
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
                            <flux:input wire:model="to" label="To" :placeholder="$contractor->email ? null : 'No email on the contractor\'s record'" />
                        </div>
                        <div class="span-2">
                            <flux:input wire:model="cc" label="CC" placeholder="Separate several emails with a comma" />
                        </div>
                        <div class="col-span-full">
                            <flux:input wire:model="subject" label="Subject" />
                        </div>
                        <div class="col-span-full">
                            <flux:textarea wire:model="message" label="Message" rows="auto" resize="vertical" />
                        </div>
                    </div>
                </flux:card>

                {{-- Each renewed worker's two files, told apart by their names (EpassFiles), then any other --}}
                <flux:card size="sm">
                    <div class="card-header">
                        <div>
                            <flux:heading>Attachments</flux:heading>
                            <div class="card-header-text">
                                <flux:text inline>{{ $this->renewed->isEmpty() ? 'No ePass to send: JIM renewed none of these workers.' : 'Each worker\'s ePass and TP CIDB.' }}</flux:text>
                                <x-info about="attachments">
                                    <p>Name each file by the worker's passport no., and SKIM puts it with the right worker: A04103260.pdf is the ePass, A04103260-TP.pdf the TP CIDB.</p>
                                    <p>Files uploaded here stay in the renewal's documents, even if the email is sent later.</p>
                                    <p>All the files of an email can be up to {{ \Illuminate\Support\Number::fileSize($this::MAX_ATTACHED) }}. For more, notify the contractor about fewer workers at a time.</p>
                                </x-info>
                            </div>
                        </div>
                        @if ($this->renewed->isNotEmpty())
                            <flux:badge size="sm" :color="$this->missing ? 'amber' : 'green'">{{ $this->missing ? count($this->missing).' missing' : 'All attached' }}</flux:badge>
                        @endif
                    </div>

                    <div class="attach-drop">
                        <flux:file-upload wire:model="incoming" multiple accept=".{{ implode(',.', \App\Support\EpassFiles::EMAIL_TYPES) }}">
                            <flux:file-upload.dropzone heading="Drop files or click to browse" text="Named by passport no. Up to {{ \Illuminate\Support\Number::fileSize($this::MAX_FILE) }} each and {{ $this::MAX_UPLOADS }} files at a time" inline with-progress />
                        </flux:file-upload>
                        <flux:error name="incoming" />
                        <flux:error name="incoming.*" />
                        <flux:error name="attached" />
                    </div>

                    <div class="item-list">
                        @foreach ($this->renewed as $worker)
                            <div class="item-row attach-row" wire:key="attach-{{ $worker->id }}">
                                <div class="item-row-text">
                                    <flux:text variant="strong">{{ $worker->name }}</flux:text>
                                    <flux:text size="sm">{{ \App\Support\NotifyContractorEmail::passportNo($worker) }}</flux:text>
                                </div>
                                @foreach (\App\Support\EpassFiles::KINDS as $key => $file)
                                    @php $document = $this->workerFiles[$worker->id][$key]; @endphp
                                    <div class="attach-file">
                                        <div class="min-w-0">
                                            <flux:text size="sm">{{ $file['label'] }}</flux:text>
                                            @if ($document)
                                                <div class="truncate" title="{{ $document->file_name }}"><flux:text variant="strong">{{ $document->file_name }}</flux:text></div>
                                            @else
                                                <flux:text color="amber">Not uploaded yet</flux:text>
                                            @endif
                                        </div>
                                        @if ($document)
                                            <flux:button variant="ghost" size="sm" icon="x" inset="top bottom" wire:click="leaveOut({{ $document->id }})" aria-label="Leave out {{ $document->file_name }}" />
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                        @endforeach

                        @foreach ($this->otherFiles as $document)
                            <div class="item-row attach-row" wire:key="other-{{ $document->id }}">
                                <div class="item-row-text">
                                    <flux:text variant="strong">{{ $document->file_name }}</flux:text>
                                    <flux:text size="sm">{{ $document->sizeForHumans() }}</flux:text>
                                </div>
                                @if ($this->renewed->isNotEmpty() && \App\Models\RenewalDocument::suitsWorkerRecord($document->file_name))
                                    <flux:select wire:model.live="fileIs.{{ $document->id }}" size="sm" class="attach-is" aria-label="What {{ $document->file_name }} is">
                                        <flux:select.option value="">Another document</flux:select.option>
                                        @foreach ($this->renewed as $worker)
                                            @foreach (\App\Support\EpassFiles::KINDS as $key => $file)
                                                <flux:select.option value="{{ $worker->id }}:{{ $key }}">{{ $file['label'] }} · {{ $worker->name }}</flux:select.option>
                                            @endforeach
                                        @endforeach
                                    </flux:select>
                                @endif
                                <flux:button variant="ghost" size="sm" icon="x" inset="top bottom" wire:click="leaveOut({{ $document->id }})" aria-label="Leave out {{ $document->file_name }}" />
                            </div>
                        @endforeach

                        @if ($kind === 'hold')
                            <div class="item-row">
                                <div class="item-row-text">
                                    <flux:text variant="strong">Borang Bayaran Atas Talian</flux:text>
                                    <flux:text size="sm">CLAB's payment form, with its account no., for the Cancel Permit fee. Always attached.</flux:text>
                                </div>
                                <flux:button size="sm" variant="filled" wire:click="downloadPaymentForm">Download</flux:button>
                            </div>
                        @endif
                    </div>

                    @if ($this->renewed->isNotEmpty())
                        <div class="attach-records">
                            <flux:checkbox wire:model="onRecords" label="Put each worker's ePass and TP CIDB on their record too" />
                        </div>
                    @endif
                </flux:card>

                <div class="settings-actions">
                    @unless ($againId)
                        <flux:button variant="filled" wire:click="startAgain" wire:confirm="Write the email from the template again? Your changes to it go.">Start again</flux:button>
                    @endunless
                    <flux:dropdown position="top" align="end">
                        <flux:button variant="filled" icon:trailing="chevron-down">Other ways</flux:button>
                        <flux:menu>
                            <flux:menu.item x-on:click="copy()">Copy message</flux:menu.item>
                            <flux:menu.item x-on:click="open()">Open in email app</flux:menu.item>
                        </flux:menu>
                    </flux:dropdown>
                    <flux:button variant="primary" wire:click="confirmSend" :disabled="! $canSend">Send email</flux:button>
                </div>
            </div>

            {{-- Asked once more: an email can't be called back --}}
            <flux:modal name="send-email" class="save-view-modal">
                <div class="modal-form">
                    <div>
                        <flux:heading size="lg">Send this email to {{ $contractor->name }}?</flux:heading>
                        <flux:text class="card-header-text">
                            {{ $againId ? 'It is sent again. Nothing else changes on the renewal.' : 'It can\'t be called back. SKIM then marks '.($this->workers->count() === 1 ? $this->workers->first()->name : $this->workers->count().' workers').' as Contractor notified.' }}
                        </flux:text>
                    </div>

                    <div class="email-facts">
                        <flux:text>To</flux:text>
                        <flux:text variant="strong">{{ $to }}</flux:text>
                        @if (trim($cc) !== '')
                            <flux:text>CC</flux:text>
                            <flux:text variant="strong">{{ $cc }}</flux:text>
                        @endif
                        <flux:text>Files</flux:text>
                        <flux:text variant="strong">{{ $this->attached ? count($this->attached).' ('.\Illuminate\Support\Number::fileSize(array_sum(array_column($this->attached, 'size')), 1).')' : 'None' }}</flux:text>
                    </div>

                    @if ($this->missing)
                        <flux:callout color="amber" icon="triangle-exclamation-point" heading="Going without {{ count($this->missing) }} {{ str('file')->plural(count($this->missing)) }}"
                            :text="collect($this->missing)->take(4)->join(', ').(count($this->missing) > 4 ? ' and '.(count($this->missing) - 4).' more' : '').'.'" />
                    @endif

                    <div class="modal-actions">
                        <flux:modal.close>
                            <flux:button variant="filled">Cancel</flux:button>
                        </flux:modal.close>
                        <flux:button variant="primary" wire:click="send">Send email</flux:button>
                    </div>
                </div>
            </flux:modal>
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
                            {{-- Addresses only: a variable clicked still goes in the subject or the message --}}
                            <div x-on:focusin.stop>
                                <flux:input wire:model="templateCc" label="CC" badge="Optional" placeholder="Separate several emails with a comma" />
                            </div>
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
                                        <flux:button size="xs" variant="filled" x-on:click="insert({{ \Illuminate\Support\Js::from($variable) }})">{{ $variable }}</flux:button>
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
                    <flux:button variant="filled" wire:click="restoreTemplate" wire:confirm="Put SKIM's own subject and message back in the form? The CC stays. It is saved only once you save it.">Restore SKIM's template</flux:button>
                    <flux:button type="submit" variant="primary">{{ $editing === 'mine' ? 'Save my version' : 'Save everyone\'s template' }}</flux:button>
                </div>
            </form>
        </flux:tab.panel>
    </flux:tab.group>
</div>
