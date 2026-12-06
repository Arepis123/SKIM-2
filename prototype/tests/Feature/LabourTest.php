<?php

namespace Tests\Feature;

use App\Livewire\Labour\ChangeStatus;
use App\Livewire\Labour\LeaveApplications;
use App\Livewire\Labour\Workers;
use App\Livewire\Notifications\Index as Notifications;
use App\Models\ApprovalRequest;
use App\Models\Contractor;
use App\Models\LeaveApplication;
use App\Models\User;
use App\Models\Worker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use Tests\TestCase;

class LabourTest extends TestCase
{
    use RefreshDatabase;

    private function contractor(array $attributes = []): Contractor
    {
        static $n = 0;
        $n++;

        return Contractor::create(array_merge([
            'clab_id' => sprintf('CLAB%06d', $n), 'registration_no' => "R{$n}", 'name' => "Contractor {$n} Sdn. Bhd.",
            'ssm_no' => "S{$n}", 'cidb_grade' => 'G5', 'cidb_expires_at' => today()->addYear(), 'state' => 'Selangor',
            'hq_city' => 'Shah Alam', 'pic_name' => 'PIC', 'phone' => '012', 'workers' => 0, 'status' => 'active',
            'membership_status' => 'active', 'membership_expires_at' => today()->addYear(), 'registered_at' => '2026-01-01',
        ], $attributes));
    }

    private function worker(Contractor $c, string $name, array $attributes = []): Worker
    {
        static $n = 0;
        $n++;

        return $c->workerRecords()->create(array_merge([
            'name' => $name, 'passport_no' => sprintf('A%07d', $n), 'nationality' => 'Nepal',
            'permit_expires_at' => today()->addYear(), 'passport_expires_at' => today()->addYears(3), 'entered_at' => today()->subYears(2),
        ], $attributes))->fresh(); // pick up the database defaults (status, substatus, type)
    }

    private function staff(): User
    {
        return User::factory()->create(['name' => 'Aida']);
    }

    public function test_labour_menu_and_pages_are_for_staff_only(): void
    {
        $this->actingAs($this->staff())->get(route('labour.workers'))->assertOk()
            ->assertSeeInOrder(['Labour', 'All labours', 'Change Status', 'Leave application'])
            ->assertSee('All Labours');
        $this->get(route('labour.change-status'))->assertOk();
        $this->get(route('labour.leave'))->assertOk()->assertSee('Leave Applications');

        $this->actingAs(User::factory()->create(['role' => User::ROLE_MANAGEMENT]));
        $this->get(route('labour.workers'))->assertForbidden();
        $this->get(route('labour.leave'))->assertForbidden();
    }

    public function test_worker_list_searches_filters_and_sorts_across_contractors(): void
    {
        $a = $this->contractor(['name' => 'Alpha Bina']);
        $b = $this->contractor(['name' => 'Bravo Bina']);
        $this->worker($a, 'Zul Worker', ['nationality' => 'Indonesia', 'permit_no' => 'EP900516228180525F09']);
        $this->worker($b, 'Ali Worker', ['status' => 'inactive', 'substatus' => 'Runaway']);

        Livewire::actingAs($this->staff())->test(Workers::class)
            ->assertSeeInOrder(['Passport no.', 'Permit no.', 'Worker', 'Contractor'])
            ->assertSeeInOrder(['Ali Worker', 'Zul Worker'])
            ->call('sort', 'contractor')->call('sort', 'contractor')
            ->assertSeeInOrder(['Ali Worker', 'Zul Worker'])
            ->set('search', 'Alpha')->assertSee('Zul Worker')->assertDontSee('Ali Worker')
            ->set('search', '228180525F09')->assertSee('Zul Worker')->assertDontSee('Ali Worker')
            ->set('search', '')->set('status', 'inactive')->assertSee('Ali Worker')->assertDontSee('Zul Worker')
            ->assertSee('Status: Inactive')
            ->call('clearFilters')->set('nationality', 'Indonesia')->assertSee('Zul Worker')->assertDontSee('Ali Worker');
    }

    public function test_bulk_change_worker_status_by_ticking_and_by_file(): void
    {
        $c = $this->contractor();
        $one = $this->worker($c, 'Budi Santoso');
        $two = $this->worker($c, 'Agus Wijaya');

        Livewire::actingAs($this->staff())->test(ChangeStatus::class)
            ->call('toggle', $one->id)
            ->set('newSubstatus', 'Runaway')->set('reason', 'Not at site since Monday.')
            ->call('reviewSelection')
            ->assertSee('Inactive')
            ->call('applyChanges')
            ->assertSee('Status changed for 1 worker');

        $this->assertSame(['inactive', 'Runaway'], [$one->fresh()->status, $one->fresh()->substatus]);
        $change = $one->statusChanges()->first();
        $this->assertSame(['Hired', 'Runaway', 'Aida'], [$change->from_substatus, $change->to_substatus, $change->changed_by]);

        $csv = "Passport No.,Worker Name,Substatus,Reason\n"
            ."{$two->passport_no},agus  wijaya,renewal in-progress,Permit renewal submitted\n"
            ."{$one->passport_no},Budi Santoso,Runaway,Again\n"
            ."X0000000,Nobody,Hired,x\n"
            ."{$two->passport_no},Agus Wijaya,Flying,x\n";

        Livewire::actingAs($this->staff())->test(ChangeStatus::class)
            ->set('file', UploadedFile::fake()->createWithContent('workers.csv', $csv))
            ->call('reviewImport')
            ->assertHasNoErrors()
            ->assertSet('rows.0.to', 'Renewal In-Progress')
            ->assertSet('rows.0.problem', null)
            ->assertSee('Already Runaway.')
            ->assertSee('No worker with this passport no.')
            ->assertSee('Unknown substatus &quot;Flying&quot;', false)
            ->call('applyChanges');

        $this->assertSame(['active', 'Renewal In-Progress'], [$two->fresh()->status, $two->fresh()->substatus]);
    }

    public function test_change_status_from_the_worker_list_ticks_that_worker(): void
    {
        $worker = $this->worker($this->contractor(), 'Budi Santoso');

        $this->actingAs($this->staff())->get(route('labour.change-status', ['worker' => $worker->id]))
            ->assertOk()->assertSee('1 selected.');
    }

    public function test_leave_application_checks_the_worker_and_dates(): void
    {
        $c = $this->contractor();
        $ok = $this->worker($c, 'Budi Santoso', ['nationality' => 'Indonesia']);
        $permitSoon = $this->worker($c, 'Agus Wijaya', ['permit_expires_at' => today()->addDays(10)]);
        $gone = $this->worker($c, 'Rafiq Alam', ['status' => 'inactive', 'substatus' => 'Runaway']);
        $from = today()->addDays(7);

        $this->assertNull(LeaveApplication::problemFor($ok, $from, $from->copy()->addDays(14)));
        $this->assertNull(LeaveApplication::problemFor($ok, $from, $from->copy()->addDays(38))); // 39 days, as in CLAB's sample
        $this->assertStringContainsString('at most 60 days', LeaveApplication::problemFor($ok, $from, $from->copy()->addDays(70)));
        $this->assertStringContainsString('work permit expires', LeaveApplication::problemFor($permitSoon, $from, $from->copy()->addDays(14)));
        $this->assertStringContainsString('not active', LeaveApplication::problemFor($gone, $from, $from->copy()->addDays(14)));

        $page = Livewire::actingAs($this->staff())->test(LeaveApplications::class)
            ->call('startApplication', $ok->id)
            ->assertSet('destination', 'Indonesia')
            ->set('leaveReason', 'Annual home leave')->set('destination', 'Surabaya, Indonesia')
            ->set('leaveFrom', $from->toDateString())->set('returnBy', $from->copy()->addDays(13)->toDateString())
            ->assertSee('Eligible: 14 days of leave.')
            ->call('submitApplication')
            ->assertHasErrors(['transport', 'exitPoint'])
            ->set('transport', 'flight')->set('exitPoint', 'Kuala Lumpur International Airport, Terminal 1')
            ->call('submitApplication')
            ->assertHasNoErrors();

        $leave = LeaveApplication::first();
        $this->assertSame(['pending', $c->id, 'Aida'], [$leave->status, $leave->contractor_id, $leave->applied_by]);
        $this->assertSame(['flight', 'Kuala Lumpur International Airport, Terminal 1'], [$leave->transport, $leave->exit_point]);
        $this->assertMatchesRegularExpression('/^LV-\d{4}-00001$/', $leave->reference_no);

        // Overlapping leave for the same worker is refused.
        $page->call('startApplication', $ok->id)
            ->set('leaveReason', 'Wedding')->set('destination', 'Surabaya')
            ->set('leaveFrom', $from->copy()->addDays(3)->toDateString())->set('returnBy', $from->copy()->addDays(20)->toDateString())
            ->set('transport', 'ferry')->set('exitPoint', 'Port Klang Ferry Terminal')
            ->call('submitApplication')
            ->assertHasErrors('returnBy');
        $this->assertSame(1, LeaveApplication::count());
    }

    public function test_pending_leave_can_be_edited_with_travel_details_and_an_attachment(): void
    {
        \Illuminate\Support\Facades\Storage::fake();
        $c = $this->contractor();
        $worker = $this->worker($c, 'Farid Ahsanul', ['nationality' => 'Indonesia']);
        $leave = LeaveApplication::create([
            'worker_id' => $worker->id, 'contractor_id' => $c->id, 'reason' => 'Annual home leave', 'destination' => 'Indonesia',
            'leave_from' => today()->addDays(10), 'return_by' => today()->addDays(20), 'transport' => 'flight',
            'exit_point' => 'Kuala Lumpur International Airport, Terminal 1', 'status' => 'pending', 'applied_by' => 'Aida', 'applied_at' => now(),
        ]);
        $leave->assignReferenceNo();

        $page = Livewire::actingAs($this->staff())->test(LeaveApplications::class)
            ->call('editApplication', $leave->id)
            ->assertSet('editingId', $leave->id)
            ->assertSee('Edit leave application '.$leave->reference_no)
            ->set('transport', 'land')
            ->assertSet('exitPoint', '') // the airport isn't a land checkpoint
            ->set('exitPoint', 'Sultan Iskandar Building CIQ, Johor Bahru')
            ->set('returnBy', today()->addDays(25)->toDateString())
            ->set('attachment', \Illuminate\Http\UploadedFile::fake()->create('ticket.pdf', 100, 'application/pdf'))
            ->call('submitApplication')
            ->assertHasNoErrors();

        $leave->refresh();
        $this->assertSame(['land', 'Sultan Iskandar Building CIQ, Johor Bahru', 16, 'ticket.pdf'], [$leave->transport, $leave->exit_point, $leave->days(), $leave->attachment_name]);
        \Illuminate\Support\Facades\Storage::assertExists($leave->attachment_path);
        $this->assertSame(1, LeaveApplication::count());

        $page->call('downloadAttachment', $leave->id)->assertFileDownloaded('ticket.pdf');

        // Once decided, it can no longer be edited.
        $leave->update(['status' => 'approved']);
        $page->call('editApplication', $leave->id)->assertStatus(400);
    }

    public function test_approving_leave_issues_the_immigration_letter_and_return_is_recorded(): void
    {
        $c = $this->contractor(['name' => 'Mega Bina Sdn. Bhd.']);
        $worker = $this->worker($c, 'Budi Santoso', ['permit_no' => 'EP900516228180525F09']);
        $leave = LeaveApplication::create([
            'worker_id' => $worker->id, 'contractor_id' => $c->id, 'reason' => 'Annual home leave', 'destination' => 'Surabaya, Indonesia',
            'leave_from' => today()->subDays(10), 'return_by' => today()->addDays(5), 'status' => 'pending', 'applied_by' => 'Aida', 'applied_at' => now()->subDays(20),
        ]);
        $leave->assignReferenceNo();
        $user = $this->staff();
        $request = ApprovalRequest::submit($leave, $user);

        $this->actingAs($user)->get(route('leave-applications.letter', $leave))->assertNotFound();

        // Staff no longer approve: Management do, from their approval list.
        Livewire::actingAs($user)->test(LeaveApplications::class)
            ->call('showApplication', $leave->id)->assertSee('Waiting for Management approval')->assertDontSee('wire:click="act('.$leave->id.', \'approve\')', false)
            ->call('act', $leave->id, 'approve')->assertStatus(404);
        Livewire::actingAs(User::factory()->create(['role' => User::ROLE_MANAGEMENT, 'name' => 'Datuk Hamid']))->test(Notifications::class)
            ->call('showRequest', $request->id)->call('approve')->assertHasNoErrors();
        $this->assertSame('on_leave', $leave->fresh()->status());
        $this->assertSame('Datuk Hamid', $leave->fresh()->decided_by);

        $this->actingAs($user)->get(route('leave-applications.letter', $leave))->assertOk()
            ->assertSee('Immigration Department of Malaysia')
            ->assertSee('Budi Santoso')
            ->assertSee($worker->passport_no)
            ->assertSee('EP900516228180525F09')
            ->assertSee('Mega Bina Sdn. Bhd.')
            ->assertSee($leave->reference_no.'/IMM');

        Livewire::actingAs($user)->test(LeaveApplications::class)
            ->call('act', $leave->id, 'return')->set('returnedOn', today()->toDateString())->call('markReturned')
            ->assertHasNoErrors();
        $this->assertSame('returned', $leave->fresh()->status());
    }

    public function test_leave_can_be_rejected_or_cancelled_with_a_reason(): void
    {
        $c = $this->contractor();
        $make = fn () => tap(LeaveApplication::create([
            'worker_id' => $this->worker($c, 'W')->id, 'contractor_id' => $c->id, 'reason' => 'Wedding', 'destination' => 'Dhaka',
            'leave_from' => today()->addDays(10), 'return_by' => today()->addDays(20), 'status' => 'pending', 'applied_by' => 'Aida', 'applied_at' => now(),
        ]))->assignReferenceNo();
        [$a, $b] = [$make(), $make()];

        $staff = $this->staff();
        [$requestA, $requestB] = [ApprovalRequest::submit($a, $staff), ApprovalRequest::submit($b, $staff)];

        // Management reject, with a reason; staff cancel, also with a reason (the request is withdrawn).
        Livewire::actingAs(User::factory()->create(['role' => User::ROLE_MANAGEMENT]))->test(Notifications::class)
            ->call('showRequest', $requestA->id)->call('reject')->assertHasErrors('decisionNote')
            ->set('decisionNote', 'Project handover')->call('reject')->assertHasNoErrors();
        Livewire::actingAs($staff)->test(LeaveApplications::class)
            ->call('act', $b->id, 'cancel')->set('decisionNote', 'Not travelling')->call('cancel')->assertHasNoErrors();

        $this->assertSame(['rejected', 'cancelled'], [$a->fresh()->status(), $b->fresh()->status()]);
        $this->assertSame('Project handover', $a->fresh()->decision_note);
        $this->assertSame(['rejected', 'withdrawn'], [$requestA->fresh()->status, $requestB->fresh()->status]);
    }
}
