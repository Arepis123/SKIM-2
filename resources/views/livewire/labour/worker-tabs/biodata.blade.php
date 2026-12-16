{{-- Biodata tab: personal details, passport and permit, next of kin, pay and contributions --}}
<flux:card size="sm">
    <div class="card-header">
        <flux:heading>Personal details</flux:heading>
        @can('edit-module', 'labour')
            <flux:button size="sm" variant="ghost" icon="pencil" inset="top bottom" :href="route('labour.workers.edit', ['worker' => $worker, 'section' => 'personal'])" wire:navigate aria-label="Edit personal details">Edit</flux:button>
        @endcan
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
        @can('edit-module', 'labour')
            <flux:button size="sm" variant="ghost" icon="pencil" inset="top bottom" :href="route('labour.workers.edit', ['worker' => $worker, 'section' => 'passport'])" wire:navigate aria-label="Edit passport and permit">Edit</flux:button>
        @endcan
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
            @can('edit-module', 'labour')
                <flux:button size="sm" variant="ghost" icon="pencil" inset="top bottom" :href="route('labour.workers.edit', ['worker' => $worker, 'section' => 'kin'])" wire:navigate aria-label="Edit next of kin">Edit</flux:button>
            @endcan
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
            @can('edit-module', 'labour')
                <flux:button size="sm" variant="ghost" icon="pencil" inset="top bottom" :href="route('labour.workers.edit', ['worker' => $worker, 'section' => 'bank'])" wire:navigate aria-label="Edit bank and contributions">Edit</flux:button>
            @endcan
        </div>
        <div>
            <div>
                <flux:text>Bank</flux:text>
                <flux:heading>{{ $worker->bank_name ?? '—' }}</flux:heading>
            </div>

            <div>
                <flux:text>Account no.</flux:text>
                <flux:heading>{{ $worker->bank_account_no ?? '—' }}</flux:heading>
            </div>

            <div>
                <flux:text>Bank draft no.</flux:text>
                <flux:heading>{{ $worker->bank_draft_no ?? '—' }}</flux:heading>
            </div>

            <div>
                <flux:text>SOCSO no.</flux:text>
                <flux:heading>{{ $worker->socso_no ?? '—' }}</flux:heading>
            </div>

            <div>
                <flux:text>KWSP no.</flux:text>
                <flux:heading>{{ $worker->kwsp_no ?? '—' }}</flux:heading>
            </div>
        </div>
    </flux:card>
</div>
