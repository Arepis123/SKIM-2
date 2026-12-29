{{-- Biodata tab: personal details, passport and permit, next of kin, pay and contributions --}}
<flux:card size="sm">
    <div class="card-header">
        <flux:heading>Personal details</flux:heading>
    </div>
    <div>
        <div>
            <flux:text>Name</flux:text>
            <flux:heading>{{ $worker->name }}</flux:heading>
        </div>

        <div>
            <flux:text>Gender</flux:text>
            <flux:heading>{{ $worker->genderLabel() ?? '—' }}</flux:heading>
        </div>

        <div>
            <flux:text>Date of birth</flux:text>
            <flux:heading>{{ $worker->date_of_birth ? $worker->date_of_birth->format('d M Y').' (age '.$worker->age().')' : '—' }}</flux:heading>
        </div>

        <div>
            <flux:text>Place of birth</flux:text>
            <flux:heading>{{ $worker->place_of_birth ?? '—' }}</flux:heading>
        </div>

        <div>
            <flux:text>Nationality</flux:text>
            <flux:heading>{{ $worker->nationality }}</flux:heading>
        </div>

        <div>
            <flux:text>Phone</flux:text>
            <flux:heading>{{ $worker->phone ?? '—' }}</flux:heading>
        </div>

        <div>
            <flux:text>Email</flux:text>
            <flux:heading>{{ $worker->email ?? '—' }}</flux:heading>
        </div>

        <div class="sm:col-span-2">
            <flux:text>Current address</flux:text>
            <flux:heading>{{ implode(', ', $worker->addressLines()) ?: '—' }}</flux:heading>
        </div>

        <div class="sm:col-span-2">
            <flux:text>Home address</flux:text>
            <flux:heading>{{ $worker->home_address ?? '—' }}</flux:heading>
        </div>
    </div>
</flux:card>

<flux:card size="sm">
    <div class="card-header">
        <flux:heading>Passport and permit</flux:heading>
        <flux:modal.trigger name="past-passports-permits">
            <flux:button size="sm" inset="top bottom">View History</flux:button>
        </flux:modal.trigger>
    </div>
    <div>
        <div>
            <flux:text>Passport no.</flux:text>
            <flux:heading>{{ $worker->passport_no }}</flux:heading>
        </div>

        <div>
            <flux:text>Old passport no.</flux:text>
            <flux:heading>{{ $worker->old_passport_no ?? '—' }}</flux:heading>
        </div>

        <div>
            <flux:text>Place of issue</flux:text>
            <flux:heading>{{ $worker->passport_issue_place ?? '—' }}</flux:heading>
        </div>

        <div>
            <flux:text>Passport expiry</flux:text>
            <x-expiry-date :date="$worker->passport_expires_at" field />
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
            <flux:text>Date of entry</flux:text>
            <flux:heading>{{ $worker->entered_at?->format('d M Y') ?? '—' }}</flux:heading>
        </div>

        <div>
            <flux:text>Years in Malaysia</flux:text>
            <flux:heading>{{ $worker->yearsInMalaysia() ?? '—' }}</flux:heading>
        </div>
    </div>
</flux:card>

<div class="grid gap-4 lg:grid-cols-2 items-start">
    <flux:card size="sm">
        <div class="card-header">
            <flux:heading>Next of kin</flux:heading>
        </div>
        <div>
            <div>
                <flux:text>Name</flux:text>
                <flux:heading>{{ $worker->next_of_kin_name ?? '—' }}</flux:heading>
            </div>

            <div>
                <flux:text>Relationship</flux:text>
                <flux:heading>{{ $worker->next_of_kin_relationship ?? '—' }}</flux:heading>
            </div>

            <div>
                <flux:text>Phone</flux:text>
                <flux:heading>{{ $worker->next_of_kin_phone ?? '—' }}</flux:heading>
            </div>
        </div>
    </flux:card>

    <flux:card size="sm">
        <div class="card-header">
            <flux:heading>Bank and contributions</flux:heading>
        </div>
        <div>
            <div class="col-span-full">
                <flux:text>Bank accounts</flux:text>
                @if ($worker->bankAccounts->isEmpty())
                    <flux:heading>—</flux:heading>
                @else
                    <div class="bank-account-list">
                        @foreach ($worker->bankAccounts as $account)
                            <flux:heading>{{ $account->bank_name ?? '—' }}</flux:heading>
                            <div>
                                <flux:heading class="tabular">{{ $account->account_no ?? '—' }}</flux:heading>
                                @if ($account->holder_name)
                                    <flux:text size="sm">{{ $account->holder_name }}</flux:text>
                                @endif
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>

            <div>
                <flux:text>Bank draft</flux:text>
                <flux:heading>{{ $worker->bank_draft_no ?? '—' }}</flux:heading>
            </div>

            <div>
                <flux:text>SOCSO</flux:text>
                <flux:heading>{{ $worker->socso_no ?? '—' }}</flux:heading>
            </div>

            <div>
                <flux:text>EPF</flux:text>
                <flux:heading>{{ $worker->kwsp_no ?? '—' }}</flux:heading>
            </div>
        </div>
    </flux:card>
</div>

{{-- Every passport and work permit the worker had before, kept when a new one replaced it (Worker::booted). An old
     passport no. on the record with no past passport of its own (from before SKIM kept them) is listed too. --}}
@php
    $pastPassports = $worker->pastPassports;
    $pastPermits = $worker->pastPermits;
    $oldOnRecordOnly = $worker->old_passport_no && ! $pastPassports->contains('passport_no', $worker->old_passport_no);
@endphp
<flux:modal name="past-passports-permits" class="history-modal">
    <div class="modal-form">
        <div>
            <flux:heading size="lg">Past passports and permits</flux:heading>
            <flux:text class="card-header-text">{{ $worker->name }} · now passport {{ $worker->passport_no }}{{ $worker->permit_no ? ', permit '.$worker->permit_no : '' }}</flux:text>
        </div>

        <div>
            <flux:heading>Passports</flux:heading>
            @if ($pastPassports->isEmpty() && ! $oldOnRecordOnly)
                <flux:text class="card-header-text">No earlier passport on record.</flux:text>
            @else
                <flux:table class="table-compact">
                    <flux:table.columns>
                        <flux:table.column>Passport no.</flux:table.column>
                        <flux:table.column>Place of issue</flux:table.column>
                        <flux:table.column>Expiry</flux:table.column>
                        <flux:table.column>Replaced on</flux:table.column>
                        <flux:table.column>By</flux:table.column>
                        <flux:table.column>How</flux:table.column>
                        <flux:table.column>Reason</flux:table.column>
                    </flux:table.columns>
                    <flux:table.rows>
                        @foreach ($pastPassports as $passport)
                            <flux:table.row :key="'past-passport-'.$passport->id">
                                <flux:table.cell variant="strong">{{ $passport->passport_no }}</flux:table.cell>
                                <flux:table.cell>{{ $passport->issue_place ?? '—' }}</flux:table.cell>
                                <flux:table.cell>{{ $passport->expires_at?->format('d M Y') ?? '—' }}</flux:table.cell>
                                <flux:table.cell>{{ $passport->replaced_on?->format('d M Y') ?? '—' }}</flux:table.cell>
                                <flux:table.cell>{{ $passport->replaced_by ?? '—' }}</flux:table.cell>
                                <flux:table.cell>{{ $passport->note ?? '—' }}</flux:table.cell>
                                <flux:table.cell>{{ $passport->reason ?? '—' }}</flux:table.cell>
                            </flux:table.row>
                        @endforeach
                        @if ($oldOnRecordOnly)
                            <flux:table.row key="past-passport-old">
                                <flux:table.cell variant="strong">{{ $worker->old_passport_no }}</flux:table.cell>
                                <flux:table.cell>—</flux:table.cell>
                                <flux:table.cell>—</flux:table.cell>
                                <flux:table.cell>—</flux:table.cell>
                                <flux:table.cell>—</flux:table.cell>
                                <flux:table.cell>The old passport no. on the record</flux:table.cell>
                                <flux:table.cell>—</flux:table.cell>
                            </flux:table.row>
                        @endif
                    </flux:table.rows>
                </flux:table>
            @endif
        </div>

        <div>
            <flux:heading>Work permits (PLKS)</flux:heading>
            @if ($pastPermits->isEmpty())
                <flux:text class="card-header-text">No earlier permit on record.</flux:text>
            @else
                <flux:table class="table-compact">
                    <flux:table.columns>
                        <flux:table.column>Permit no.</flux:table.column>
                        <flux:table.column>Expiry</flux:table.column>
                        <flux:table.column>Replaced on</flux:table.column>
                        <flux:table.column>By</flux:table.column>
                        <flux:table.column>How</flux:table.column>
                    </flux:table.columns>
                    <flux:table.rows>
                        @foreach ($pastPermits as $permit)
                            <flux:table.row :key="'past-permit-'.$permit->id">
                                <flux:table.cell variant="strong">{{ $permit->permit_no ?? '—' }}</flux:table.cell>
                                <flux:table.cell>{{ $permit->expires_at?->format('d M Y') ?? '—' }}</flux:table.cell>
                                <flux:table.cell>{{ $permit->replaced_on?->format('d M Y') ?? '—' }}</flux:table.cell>
                                <flux:table.cell>{{ $permit->replaced_by ?? '—' }}</flux:table.cell>
                                <flux:table.cell>{{ $permit->note ?? '—' }}</flux:table.cell>
                            </flux:table.row>
                        @endforeach
                    </flux:table.rows>
                </flux:table>
            @endif
        </div>

        <div class="modal-actions">
            <flux:modal.close>
                <flux:button variant="filled">Close</flux:button>
            </flux:modal.close>
        </div>
    </div>
</flux:modal>
