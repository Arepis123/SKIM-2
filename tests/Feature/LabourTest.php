<?php

namespace Tests\Feature;

use App\Jobs\ExportList;
use App\Livewire\Contractors\Index as ContractorList;
use App\Livewire\Labour\ChangeStatus;
use App\Livewire\Labour\Dashboard;
use App\Livewire\Labour\LeaveApplicationForm;
use App\Livewire\Labour\LeaveApplications;
use App\Livewire\Labour\WorkerDetails;
use App\Livewire\Labour\Workers;
use App\Livewire\Notifications\Index as Notifications;
use App\Models\ActivityLog;
use App\Models\ApprovalRequest;
use App\Models\Contractor;
use App\Models\LeaveApplication;
use App\Models\ListOption;
use App\Models\PoliceReport;
use App\Models\User;
use App\Models\Worker;
use App\Models\WorkerContract;
use App\Models\WorkerDocument;
use App\Support\OptionLists;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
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
            ->assertSeeInOrder(['Labour', 'All Labours', 'Change Status', 'Leave Application'])
            ->assertSee('All Labours');
        $this->get(route('labour.change-status'))->assertOk();
        $this->get(route('labour.leave'))->assertOk()->assertSee('Leave Applications');
        $this->get(route('labour.leave.create'))->assertOk()->assertSee('New Leave Application');

        $this->actingAs(User::factory()->create(['role' => User::ROLE_MANAGEMENT]));
        $this->get(route('labour.workers'))->assertForbidden();
        $this->get(route('labour.leave'))->assertForbidden();
        $this->get(route('labour.leave.create'))->assertForbidden();
    }

    public function test_worker_list_searches_filters_and_sorts_across_contractors(): void
    {
        $a = $this->contractor(['name' => 'Alpha Bina']);
        $b = $this->contractor(['name' => 'Bravo Bina']);
        $zul = $this->worker($a, 'Zul Worker', ['nationality' => 'Indonesia', 'permit_no' => 'EP900516228180525F09', 'old_passport_no' => 'K5000002']);
        $zul->pastPassports()->create(['passport_no' => 'K5000001']);
        $this->worker($b, 'Ali Worker', ['status' => 'inactive', 'substatus' => 'Runaway']);

        Livewire::actingAs($this->staff())->test(Workers::class)
            ->assertSeeInOrder(['Passport no.', 'Worker', 'Contractor'])->assertDontSee('EP900516228180525F09')
            ->assertSeeInOrder(['Ali Worker', 'Zul Worker'])
            ->call('sort', 'contractor')->call('sort', 'contractor')
            ->assertSeeInOrder(['Ali Worker', 'Zul Worker'])
            ->set('search', 'Alpha')->assertSee('Zul Worker')->assertDontSee('Ali Worker')
            ->set('search', '228180525F09')->assertSee('Zul Worker')->assertDontSee('Ali Worker')
            // An old or past passport no. finds the worker too
            ->set('search', 'k5000002')->assertSee('Zul Worker')->assertDontSee('Ali Worker')
            ->set('search', 'K5000001')->assertSee('Zul Worker')->assertDontSee('Ali Worker')
            ->set('search', '')->set('status', 'inactive')->assertSee('Ali Worker')->assertDontSee('Zul Worker')
            ->assertSee('Status: Inactive')
            ->call('clearFilters')->set('nationality', 'Indonesia')->assertSee('Zul Worker')->assertDontSee('Ali Worker');
    }

    public function test_worker_list_saves_views_apart_from_the_other_lists(): void
    {
        $c = $this->contractor();
        $this->worker($c, 'Zul Worker', ['nationality' => 'Indonesia']);
        $this->worker($c, 'Ali Worker');

        $list = Livewire::actingAs($this->staff())->test(Workers::class)
            ->set('nationality', 'Indonesia')
            ->set('viewName', 'Indonesians')->call('saveView')->assertHasNoErrors()
            ->call('clearFilters')->assertSee('Ali Worker');
        $view = $list->instance()->savedViews[0];

        $list->call('applyView', $view['id'])
            ->assertSet('nationality', 'Indonesia')->assertSee('Zul Worker')->assertDontSee('Ali Worker');
        $this->assertSame($view['id'], $list->instance()->activeViewId);

        Livewire::test(Workers::class)->assertSee('Indonesians');
        Livewire::test(ContractorList::class)->assertDontSee('Indonesians');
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

        // It is on the worker's Activity straight away: to and from what, why and by whom
        Livewire::test(WorkerDetails::class, ['worker' => $one])
            ->assertSeeInOrder(['Activity', 'Status changed to Inactive · Runaway', 'From Active · Hired. Not at site since Monday. By Aida.']);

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

    public function test_a_file_changes_the_latest_record_of_a_worker_who_came_back(): void
    {
        $now = $this->worker($this->contractor(), 'Budi Santoso', ['passport_no' => 'C1234567']);
        $before = $this->worker($this->contractor(), 'Budi Santoso', ['passport_no' => 'C1234567', 'status' => 'inactive', 'substatus' => 'Com/Deported', 'came_back_as_id' => $now->id]);
        $review = fn () => Livewire::actingAs($this->staff())->test(ChangeStatus::class)
            ->set('file', UploadedFile::fake()->createWithContent('workers.csv', "Passport No.,Worker Name,Substatus,Reason\nc 1234567,Budi Santoso,Runaway,Not at site"))
            ->call('reviewImport')->assertHasNoErrors();

        $review()->assertSet('rows.0.worker_id', $now->id)->call('applyChanges');
        $this->assertSame(['Runaway', 'Com/Deported'], [$now->fresh()->substatus, $before->fresh()->substatus]);

        // Their passport replaced since, only the old record has that no.
        $now->fresh()->update(['passport_no' => 'C7654321']);
        $review()->assertSet('rows.0.problem', "This is their old record: they came back as a new worker, now at {$now->contractor->name} (Runaway), with passport no. C7654321. Use that no. in the file.");
    }

    public function test_change_status_from_the_worker_list_ticks_that_worker(): void
    {
        $worker = $this->worker($this->contractor(), 'Budi Santoso');

        $this->actingAs($this->staff())->get(route('labour.change-status', ['worker' => $worker->id]))
            ->assertOk()->assertSee('1 selected.');

        Livewire::withQueryParams(['worker' => $worker->id])->test(ChangeStatus::class)->assertSet('tab', 'change')->assertSet('mode', 'select');
    }

    public function test_change_status_opens_on_new_change_with_two_ways_to_choose_the_workers(): void
    {
        $budi = $this->worker($this->contractor(), 'Budi Santoso');

        // The ticks and the form are kept while looking at the other way
        Livewire::actingAs($this->staff())->test(ChangeStatus::class)
            ->assertSet('tab', 'change')->assertSet('mode', 'select')
            ->assertSee('Same substatus and reason for every worker you tick.')->assertDontSee('Download template')
            ->call('toggle', $budi->id)->set('reason', 'Absconded from site.')
            ->set('mode', 'import')
            ->assertSee('Each row of the file has its own substatus and reason.')->assertSee('Download template')->assertDontSee('Tick the workers to change.')
            ->set('mode', 'select')
            ->assertSee('1 selected.')->assertSet('reason', 'Absconded from site.');

        Livewire::withQueryParams(['mode' => 'import'])->test(ChangeStatus::class)->assertSet('tab', 'change')->assertSee('Download template');
        Livewire::withQueryParams(['tab' => 'nonsense', 'mode' => 'nonsense'])->test(ChangeStatus::class)->assertSet('tab', 'change')->assertSet('mode', 'select');
    }

    public function test_change_status_history_lists_every_workers_changes_newest_first(): void
    {
        $c = $this->contractor();
        $budi = $this->worker($c, 'Budi Santoso', ['passport_no' => 'B1000001']);
        $agus = $this->worker($c, 'Agus Wijaya', ['passport_no' => 'A1000002']);
        $this->travelTo('2025-11-20 09:00', fn () => $budi->changeSubstatus('Runaway', 'Absconded from site.', 'Officer Aminah'));
        $this->travelTo('2026-12-01 11:30', fn () => $budi->changeSubstatus('Hired', 'Found and back at work.', 'Officer Aminah'));
        $this->travelTo('2026-12-14 15:05');
        $agus->changeSubstatus('Cancel Permit', 'Police report lodged.', 'Aida');

        // The time today, the day this year, the full date before; the full date and time on hover
        $history = Livewire::actingAs($this->staff())->withQueryParams(['tab' => 'history'])->test(ChangeStatus::class)
            ->assertSet('tab', 'history')
            ->assertSeeInOrder(['Status history', '3:05 pm', 'A1000002', 'Agus Wijaya', 'Cancel Permit', 'Police report lodged.', '01 Dec', 'Budi Santoso', 'Found and back at work.', '20 Nov 2025', 'Absconded from site.'])
            ->assertSee('title="01 Dec 2026, 11:30 am"', false)
            ->assertSee(route('labour.workers.show', $agus), false);

        $history->set('historySearch', 'Aminah')->assertSee('Found and back at work.')->assertDontSee('Police report lodged.')
            ->set('historySubstatus', 'Runaway')->assertSee('Absconded from site.')->assertDontSee('Found and back at work.')
            ->call('clearHistoryFilters')->assertSee('Police report lodged.')
            ->set('historySearch', 'A1000002')->assertSee('Police report lodged.')->assertDontSee('Absconded from site.')
            ->call('clearHistoryFilters');

        // Every column sorts, and again the other way; the newest first among equals
        $history->call('sortHistory', 'worker')->assertSeeInOrder(['Police report lodged.', 'Found and back at work.', 'Absconded from site.'])
            ->call('sortHistory', 'worker')->assertSeeInOrder(['Found and back at work.', 'Absconded from site.', 'Police report lodged.'])
            ->call('sortHistory', 'passport')->assertSeeInOrder(['Police report lodged.', 'Found and back at work.', 'Absconded from site.'])
            ->call('sortHistory', 'to')->assertSeeInOrder(['Police report lodged.', 'Found and back at work.', 'Absconded from site.'])
            ->call('sortHistory', 'date')->assertSeeInOrder(['Absconded from site.', 'Found and back at work.', 'Police report lodged.'])
            ->call('sortHistory', 'nonsense')->assertSet('historySortBy', 'date');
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

        // "Apply for leave" on a worker opens the page with the worker chosen.
        $this->actingAs($this->staff())->get(route('labour.leave.create', ['worker' => $ok->id]))->assertOk()->assertSee('Budi Santoso');

        Livewire::actingAs($this->staff())->withQueryParams(['worker' => $ok->id])->test(LeaveApplicationForm::class)
            ->assertSet('destination', 'Indonesia')
            ->set('leaveReason', 'Annual home leave')->set('destination', 'Surabaya, Indonesia')
            ->set('leaveFrom', $from->toDateString())->set('returnBy', $from->copy()->addDays(13)->toDateString())
            ->assertSee('Eligible: 14 days of leave.')
            ->call('submit')
            ->assertHasErrors(['transport', 'exitPoint'])
            ->set('transport', 'flight')->set('exitPoint', 'Kuala Lumpur International Airport, Terminal 1')
            ->call('submit')
            ->assertHasNoErrors()
            ->assertRedirect(route('labour.leave'));

        $leave = LeaveApplication::first();
        $this->assertSame(['pending', $c->id, 'Aida'], [$leave->status, $leave->contractor_id, $leave->applied_by]);
        $this->assertSame(['flight', 'Kuala Lumpur International Airport, Terminal 1'], [$leave->transport, $leave->exit_point]);
        $this->assertMatchesRegularExpression('/^LV-\d{4}-00001$/', $leave->reference_no);

        // Overlapping leave for the same worker is refused.
        Livewire::withQueryParams(['worker' => $ok->id])->test(LeaveApplicationForm::class)
            ->set('leaveReason', 'Wedding')->set('destination', 'Surabaya')
            ->set('leaveFrom', $from->copy()->addDays(3)->toDateString())->set('returnBy', $from->copy()->addDays(20)->toDateString())
            ->set('transport', 'ferry')->set('exitPoint', 'Port Klang Ferry Terminal')
            ->call('submit')
            ->assertHasErrors('returnBy');
        $this->assertSame(1, LeaveApplication::count());
    }

    public function test_draft_leave_is_edited_with_travel_details_and_an_attachment_and_sent_again(): void
    {
        Storage::fake();
        $c = $this->contractor();
        $worker = $this->worker($c, 'Farid Ahsanul', ['nationality' => 'Indonesia']);
        $leave = LeaveApplication::create([
            'worker_id' => $worker->id, 'contractor_id' => $c->id, 'reason' => 'Annual home leave', 'destination' => 'Indonesia',
            'leave_from' => today()->addDays(10), 'return_by' => today()->addDays(20), 'transport' => 'flight',
            'exit_point' => 'Kuala Lumpur International Airport, Terminal 1', 'status' => 'draft', 'applied_by' => 'Aida', 'applied_at' => now(),
            'attachment_path' => UploadedFile::fake()->create('old.pdf', 10)->store('leave-attachments'), 'attachment_name' => 'old.pdf',
        ]);
        $leave->assignReferenceNo();
        $old = $leave->attachment_path;

        $staff = $this->staff();
        Livewire::actingAs($staff)->test(LeaveApplicationForm::class, ['leave' => $leave])
            ->assertSet('editingId', $leave->id)
            ->assertSee('Edit Leave Application '.$leave->reference_no)
            ->set('transport', 'land')
            ->assertSet('exitPoint', '') // the airport isn't a land checkpoint
            ->set('exitPoint', 'Sultan Iskandar Building CIQ, Johor Bahru')
            ->set('returnBy', today()->addDays(25)->toDateString())
            ->assertSee('old.pdf')->set('removeAttachment', true)
            ->set('attachment', UploadedFile::fake()->create('ticket.pdf', 100, 'application/pdf'))
            ->call('submit')
            ->assertHasNoErrors();

        $leave->refresh();
        $this->assertSame('pending', $leave->status);
        Storage::assertMissing($old);
        $this->assertSame(['land', 'Sultan Iskandar Building CIQ, Johor Bahru', 16, 'ticket.pdf'], [$leave->transport, $leave->exit_point, $leave->days(), $leave->attachment_name]);
        Storage::assertExists($leave->attachment_path);
        $this->assertSame(1, LeaveApplication::count());

        Livewire::test(LeaveApplications::class)->call('downloadAttachment', $leave->id)->assertFileDownloaded('ticket.pdf');

        // Sent, or decided, it can no longer be edited.
        $this->actingAs($staff)->get(route('labour.leave.edit', $leave))->assertForbidden();
        $leave->update(['status' => 'approved']);
        $this->get(route('labour.leave.edit', $leave))->assertForbidden();
    }

    public function test_leave_reasons_come_from_configuration_and_an_application_keeps_its_hidden_one(): void
    {
        $c = $this->contractor();
        $worker = $this->worker($c, 'Budi Santoso', ['nationality' => 'Indonesia']);
        $other = $this->worker($c, 'Agus Wijaya', ['nationality' => 'Indonesia']);
        $this->assertSame(['Company financial problems', 'Others'], array_slice(OptionLists::values('leave-reasons'), -2), 'Later reasons go before "Others".');
        ListOption::factory()->create(['list' => 'leave-reasons', 'value' => 'Hari Raya']);
        ListOption::where('list', 'leave-reasons')->where('value', 'Wedding')->update(['is_active' => false]);
        $from = today()->addDays(7);
        $trip = [
            'destination' => 'Surabaya', 'leaveFrom' => $from->toDateString(), 'returnBy' => $from->copy()->addDays(13)->toDateString(),
            'transport' => 'flight', 'exitPoint' => 'Kuala Lumpur International Airport, Terminal 1',
        ];
        $wedding = $this->leave($worker, ['status' => 'draft', 'leave_from' => $from, 'return_by' => $from->copy()->addDays(10), 'transport' => 'flight', 'exit_point' => $trip['exitPoint']]);

        // A new application: the added reason, never the hidden one.
        Livewire::actingAs($this->staff())->withQueryParams(['worker' => $other->id])->test(LeaveApplicationForm::class)
            ->fill($trip)->set('leaveReason', 'Wedding')->call('submit')->assertHasErrors('leaveReason')
            ->set('leaveReason', 'Hari Raya')->call('submit')->assertHasNoErrors();

        // The draft keeps its hidden reason when edited; the filter still offers it.
        Livewire::test(LeaveApplicationForm::class, ['leave' => $wedding])->assertSet('leaveReason', 'Wedding')->call('submit')->assertHasNoErrors();
        $this->assertSame(['Wedding', 'Hari Raya'], [$wedding->fresh()->reason, LeaveApplication::where('worker_id', $other->id)->value('reason')]);
        $this->assertContains('Wedding', OptionLists::filterValues('leave-reasons'));
        $this->assertNotContains('Wedding', OptionLists::values('leave-reasons'));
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
        $request = ApprovalRequest::send($leave, $user);

        $this->actingAs($user)->get(route('leave-applications.letter', $leave))->assertNotFound();

        // Staff no longer approve: the CEO does, from their approval list.
        Livewire::actingAs($user)->test(LeaveApplications::class)
            ->call('showApplication', $leave->id)->assertSee('Pending: Approved by CEO')->assertDontSee('wire:click="act('.$leave->id.', \'approve\')', false)
            ->call('act', $leave->id, 'approve')->assertStatus(404);
        Livewire::actingAs($ceo = User::factory()->ceo()->create(['name' => 'Datuk Hamid']))->test(Notifications::class)
            ->call('showRequest', $request->id)->call('approve')->assertHasNoErrors();
        $this->assertSame('on_leave', $leave->fresh()->status());
        $this->assertSame('Datuk Hamid', $leave->fresh()->decided_by);
        // The leave had already started: the worker is away from now, by the CEO who approved it
        $this->assertSame(['inactive', 'Leave With Notice'], [$worker->fresh()->status, $worker->fresh()->substatus]);
        $this->assertSame('Datuk Hamid', $worker->statusChanges()->sole()->changed_by);
        $this->assertSame([$ceo->id], ActivityLog::where('subject_type', $worker->getMorphClass())->where('subject_id', $worker->id)
            ->where('action', 'updated')->pluck('user_id')->unique()->values()->all());

        $this->actingAs($user)->get(route('leave-applications.letter', $leave))->assertOk()
            ->assertSee('Immigration Department of Malaysia')
            ->assertSee('Budi Santoso')
            ->assertSee($worker->passport_no)
            ->assertSee('EP900516228180525F09')
            ->assertSee('Mega Bina Sdn. Bhd.')
            ->assertSee($leave->reference_no.'/IMM');
        // Opened, so in the Activity Logs; the letter not yet printable left nothing
        $this->assertSame([[$leave->id, 'Letter: Immigration, home leave (to print)']], ActivityLog::where('action', 'viewed')->get()->map(fn (ActivityLog $entry) => [$entry->subject_id, $entry->description])->all());

        Livewire::actingAs($user)->test(LeaveApplications::class)
            ->call('act', $leave->id, 'return')->set('returnedOn', today()->toDateString())->call('markReturned')
            ->assertHasNoErrors();
        $this->assertSame('returned', $leave->fresh()->status());
        $this->assertSame(['active', 'Hired'], [$worker->fresh()->status, $worker->fresh()->substatus]);
    }

    public function test_a_worker_is_leave_with_notice_from_the_leave_date_until_they_are_back(): void
    {
        $c = $this->contractor();
        $away = $this->worker($c, 'Budi Santoso', ['type' => 'outsource', 'substatus' => 'Renewal In-Progress']);
        WorkerContract::create(['contractor_id' => $c->id, 'worker_id' => $away->id, 'period_months' => 12,
            'starts_at' => today()->subMonths(6), 'ends_at' => today()->subMonths(6)->addYear()->subDay()]);
        $leave = $this->leave($away, ['leave_from' => today(), 'return_by' => today()->addDays(14), 'reference_no' => 'LV-2612-00001']);
        $notYet = $this->leave($this->worker($c, 'Agus Wijaya'), ['leave_from' => today()->addDay()]);
        $pending = $this->leave($this->worker($c, 'Rizal Hakim'), ['leave_from' => today()->subDay(), 'status' => 'pending']);
        $runaway = $this->leave($this->worker($c, 'Dedi Kurnia', ['status' => 'inactive', 'substatus' => 'Runaway']), ['leave_from' => today()->subDay()]);
        $changed = $this->leave($this->worker($c, 'Eko Prasetyo'), ['leave_from' => today()->subDays(3)]);

        $this->artisan('skim:mark-workers-on-leave')->expectsOutput('Marked 2 workers as away on leave.')->assertSuccessful();

        $away->refresh();
        $this->assertSame(['inactive', 'Leave With Notice'], [$away->status, $away->substatus]);
        $this->assertSame(['Renewal In-Progress', 'On leave LV-2612-00001, '.today()->format('d M Y').' to '.today()->addDays(14)->format('d M Y').'.', 'SKIM (automatic)'],
            [$away->statusChanges()->sole()->from_substatus, $away->statusChanges()->sole()->reason, $away->statusChanges()->sole()->changed_by]);
        $this->assertNull($away->contracts()->sole()->ended_at, 'They are coming back: the outsource contract carries on.');
        foreach ([$notYet, $pending] as $untouched) {
            $this->assertSame(['active', 'Hired'], [$untouched->worker->fresh()->status, $untouched->worker->fresh()->substatus]);
        }
        $this->assertSame('Runaway', $runaway->worker->fresh()->substatus);

        // Once per leave: staff changing it while the worker is away stands, now and on their return
        $changed->worker->fresh()->changeSubstatus('Runaway', 'Not at the airport.', 'Aida');
        $this->artisan('skim:mark-workers-on-leave')->expectsOutput('Marked 0 workers as away on leave.');

        $this->travel(2)->days();
        $staff = $this->staff();
        foreach ([$leave, $changed] as $back) {
            Livewire::actingAs($staff)->test(LeaveApplications::class)
                ->call('act', $back->id, 'return')->set('returnedOn', today()->toDateString())->call('markReturned')->assertHasNoErrors();
        }
        $this->assertSame(['active', 'Renewal In-Progress'], [$away->fresh()->status, $away->fresh()->substatus]);
        $this->assertSame(['Back from leave LV-2612-00001.', 'Aida'], [$away->statusChanges()->first()->reason, $away->statusChanges()->first()->changed_by]);
        $this->assertSame('Runaway', $changed->worker->fresh()->substatus);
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
        [$requestA, $requestB] = [ApprovalRequest::send($a, $staff), ApprovalRequest::send($b, $staff)];

        // The CEO rejects, with a reason; staff cancel, also with a reason (the request is withdrawn).
        Livewire::actingAs(User::factory()->ceo()->create())->test(Notifications::class)
            ->call('showRequest', $requestA->id)->call('reject')->assertHasErrors('decisionNote')
            ->set('decisionNote', 'Project handover')->call('reject')->assertHasNoErrors();
        Livewire::actingAs($staff)->test(LeaveApplications::class)
            ->call('act', $b->id, 'cancel')->set('decisionNote', 'Not travelling')->call('cancel')->assertHasNoErrors();

        $this->assertSame(['rejected', 'cancelled'], [$a->fresh()->status(), $b->fresh()->status()]);
        $this->assertSame('Project handover', $a->fresh()->decision_note);
        $this->assertSame(['rejected', 'withdrawn'], [$requestA->fresh()->status, $requestB->fresh()->status]);
    }

    private function leave(Worker $worker, array $attributes): LeaveApplication
    {
        return LeaveApplication::create(array_merge([
            'worker_id' => $worker->id, 'contractor_id' => $worker->contractor_id, 'reason' => 'Wedding', 'destination' => 'Kathmandu',
            'leave_from' => today()->addDays(5), 'return_by' => today()->addDays(30), 'status' => 'approved', 'applied_by' => 'Aida', 'applied_at' => now()->subDays(10),
        ], $attributes));
    }

    public function test_labour_dashboard_counts_workers_and_open_leave(): void
    {
        $c = $this->contractor();
        $ram = $this->worker($c, 'Ram', ['permit_expires_at' => today()->addDays(30), 'passport_expires_at' => today()->addDays(60), 'created_at' => today()->startOfMonth()]);
        $hari = $this->worker($c, 'Hari', ['type' => 'outsource', 'passport_expires_at' => today()->addDays(61)]);
        $karim = $this->worker($c, 'Karim', ['nationality' => 'Bangladesh', 'passport_expires_at' => today()->subDay()]);
        $this->worker($c, 'Gone', ['nationality' => 'India', 'status' => 'inactive', 'substatus' => 'Runaway', 'created_at' => today()->startOfMonth()->subSecond()]);
        $this->leave($ram, ['status' => 'pending']);
        $this->leave($hari, ['leave_from' => today()->addDay()]);
        $this->leave($karim, ['leave_from' => today()]);
        $this->leave($ram, ['leave_from' => today()->subDays(20), 'return_by' => today()->subDays(2)]);
        $this->leave($hari, ['leave_from' => today()->subDays(40), 'return_by' => today()->subDays(20), 'returned_at' => today()->subDays(21)]);
        $rows = fn (array $rows) => array_map(fn (array $row) => [$row['label'], $row['count']], $rows);

        $dashboard = Livewire::actingAs($this->staff())->test(Dashboard::class)->instance();

        $this->assertSame(['active' => 3, 'inactive' => 1, 'added' => 3, 'addedLastMonth' => 1, 'expiring' => 1, 'notBack' => 1], $dashboard->stats);
        $this->assertSame([['Nepal', 2], ['Bangladesh', 1]], $rows($dashboard->nationalityRows));
        $this->assertSame([['Normal', 2], ['Outsource', 1]], $rows($dashboard->typeRows));
        $this->assertSame([['Expired', 1], ['Within 60 days', 1], ['61 days to 6 months', 1], ['More than 6 months', 0]], $rows($dashboard->passportRows));
        $this->assertSame([['Draft', 0], ['Pending approval', 1], ['Approved', 1], ['On leave', 1], ['Not returned', 1]], $rows($dashboard->leaveRows));
        $this->assertSame(
            [
                route('labour.workers', ['status' => 'active', 'nationality' => 'Nepal']), route('labour.workers', ['status' => 'active', 'type' => 'outsource']),
                route('labour.workers', ['status' => 'active', 'passport' => 'expired', 'sortBy' => 'passport_expires_at']), route('labour.leave', ['status' => 'on_leave']),
            ],
            [$dashboard->nationalityRows[0]['url'], $dashboard->typeRows[1]['url'], $dashboard->passportRows[0]['url'], $dashboard->leaveRows[3]['url']],
        );

        $this->get(route('labour.dashboard'))->assertOk()
            ->assertSeeInOrder(['Dashboard', 'All Labours', 'Change Status', 'Leave Application', 'Labour Dashboard']);
    }

    public function test_leave_list_counts_leave_starting_today_as_on_leave_and_day_14_as_upcoming(): void
    {
        $c = $this->contractor();
        $this->leave($this->worker($c, 'Leaves Today'), ['leave_from' => today()]);
        $this->leave($this->worker($c, 'Leaves In Two Weeks'), ['leave_from' => today()->addDays(14)]);
        $this->leave($this->worker($c, 'Leaves Later'), ['leave_from' => today()->addDays(15)]);

        $list = Livewire::actingAs($this->staff())->test(LeaveApplications::class);
        $shown = fn () => collect($list->instance()->applications->items())->map(fn (LeaveApplication $leave) => $leave->worker->name)->sort()->values()->all();

        $list->set('status', 'on_leave');
        $this->assertSame(['Leaves Today'], $shown());

        $list->set('status', 'approved');
        $this->assertSame(['Leaves In Two Weeks', 'Leaves Later'], $shown());

        $list->set('status', '')->set('upcoming', true);
        $this->assertSame(['Leaves In Two Weeks', 'Leaves Today'], $shown());
    }

    public function test_leave_status_filter_counts_each_application_under_the_status_it_shows(): void
    {
        $worker = $this->worker($this->contractor(), 'Ram');
        $this->leave($worker, ['status' => 'pending']);
        $this->leave($worker, ['leave_from' => today()->addDay()]);
        $this->leave($worker, ['leave_from' => today()]);
        $this->leave($worker, ['leave_from' => today()->subDays(5), 'return_by' => today()]);
        $this->leave($worker, ['leave_from' => today()->subDays(20), 'return_by' => today()->subDay()]);
        $this->leave($worker, ['leave_from' => today()->subDays(20), 'return_by' => today()->subDays(2), 'returned_at' => today()->subDays(3)]);
        $this->leave($worker, ['status' => 'rejected']);
        $this->leave($worker, ['status' => 'cancelled']);

        $counts = Livewire::actingAs($this->staff())->test(LeaveApplications::class)->instance()->statusCounts;

        ksort($counts);
        $this->assertSame(['approved' => 1, 'cancelled' => 1, 'on_leave' => 2, 'overdue' => 1, 'pending' => 1, 'rejected' => 1, 'returned' => 1], $counts);
    }

    public function test_leave_worker_picker_lists_active_workers_first_then_the_others(): void
    {
        $c = $this->contractor();
        $this->worker($c, 'Zainal');
        $this->worker($c, 'Aaron', ['status' => 'inactive', 'substatus' => 'Runaway']);
        $this->worker($c, 'Budi');

        $options = Livewire::actingAs($this->staff())->test(LeaveApplicationForm::class)->instance()->workerOptions;

        $this->assertSame(['Budi', 'Zainal', 'Aaron'], $options->pluck('name')->all());
    }

    public function test_worker_list_exports_every_matching_worker_in_the_order_shown_with_the_users_columns(): void
    {
        Queue::fake();
        Storage::fake();
        $alpha = $this->contractor(['name' => 'Alpha Bina']);
        $bravo = $this->contractor(['name' => 'Bravo Bina']);
        $zul = $this->worker($alpha, 'Zul Worker', ['permit_no' => 'PLKS-1']);
        $ali = $this->worker($bravo, 'Ali Worker', ['date_of_birth' => today()->subYears(30)->subDay()]);
        $mei = $this->worker($alpha, 'Mei Worker');
        $staff = $this->staff();

        // Edit columns, in the gear menu: Worker, then the CLAB ID, permit no. and age, which the list doesn't show by default
        Livewire::actingAs($staff)->test(Workers::class)->set('sortBy', 'contractor')->set('sortDirection', 'desc')
            ->call('startArrange')->set('picked', ['name', 'clab_id', 'permit_no', 'age'])->call('saveColumns')
            ->assertSeeInOrder([$ali->passport_no, 'Ali Worker', $bravo->clab_id, '30', $mei->passport_no])
            ->call('export');
        Queue::pushed(ExportList::class)->sole()->handle();

        $notice = $staff->notifications()->sole();
        $this->assertSame('3 workers (whole list). The file is kept for 7 days.', $notice->data['text']);
        $csv = $this->actingAs($staff)->get($notice->data['url'])->assertOk()->streamedContent();
        $this->assertSame([
            ['Passport no.', 'Worker', 'CLAB ID', 'Permit no. (PLKS)', 'Age'],
            [$ali->passport_no, 'Ali Worker', $bravo->clab_id, '', '30'],
            [$mei->passport_no, 'Mei Worker', $alpha->clab_id, '', ''],
            [$zul->passport_no, 'Zul Worker', $alpha->clab_id, 'PLKS-1', ''],
        ], array_map(fn (string $line) => str_getcsv($line, escape: ''), explode("\n", trim(Str::after($csv, "\xEF\xBB\xBF")))));

        // Only while they still open Labour
        $staff->update(['modules' => ['contractor']]);
        $this->get($notice->data['url'])->assertNotFound();
    }

    public function test_worker_list_filters_by_how_soon_the_passport_expires(): void
    {
        $c = $this->contractor();
        foreach (['Yesterday' => -1, 'Today' => 0, 'Day 60' => 60, 'Day 61' => 61] as $name => $days) {
            $this->worker($c, $name, ['passport_expires_at' => today()->addDays($days)]);
        }
        $this->worker($c, 'Six Months', ['passport_expires_at' => today()->addMonths(6)]);
        $this->worker($c, 'Later', ['passport_expires_at' => today()->addMonths(6)->addDay()]);

        $list = Livewire::actingAs($this->staff())->test(Workers::class);
        $shown = fn (string $band) => collect($list->set('passport', $band)->instance()->workers->items())->pluck('name')->sort()->values()->all();

        $this->assertSame(['Yesterday'], $shown('expired'));
        $this->assertSame(['Day 60', 'Today'], $shown('60d'));
        $this->assertSame(['Day 61', 'Six Months'], $shown('6m'));
        $this->assertSame(['Later'], $shown('later'));
        $list->assertSee('Passport expires: More than 6 months');
    }

    public function test_worker_list_filters_to_workers_added_this_month(): void
    {
        $c = $this->contractor();
        $this->worker($c, 'Added This Month', ['created_at' => today()->startOfMonth()]);
        $this->worker($c, 'Added Last Month', ['created_at' => today()->startOfMonth()->subSecond()]);

        $list = Livewire::actingAs($this->staff())->test(Workers::class)->set('added', true);

        $this->assertSame(['Added This Month'], collect($list->instance()->workers->items())->pluck('name')->all());
        $list->assertSee('Added this month');
    }

    public function test_worker_list_filters_by_the_13_year_limit_and_workers_held_by_clab(): void
    {
        $c = $this->contractor();
        // The limit is the day before the 13th anniversary of entry
        $this->worker($c, 'Passed Yesterday', ['entered_at' => today()->subYears(13)]);
        $limitToday = $this->worker($c, 'Limit Today', ['entered_at' => today()->subYears(13)->addDay()]);
        $this->worker($c, 'Limit In 12 Months', ['entered_at' => today()->addMonths(12)->addDay()->subYears(13)]);
        $this->worker($c, 'Limit Later', ['entered_at' => today()->addMonths(12)->addDays(2)->subYears(13)]);
        $this->worker($c, 'No Entry Date', ['entered_at' => null]);
        $this->worker(Contractor::clab(), 'Held By Clab');

        $list = Livewire::actingAs($this->staff())->test(Workers::class);
        $shown = fn (string $filter, mixed $value) => collect($list->set($filter, $value)->instance()->workers->items())->pluck('name')->sort()->values()->all();

        $this->assertSame(['Passed Yesterday'], $shown('limit', 'over'));
        $this->assertSame(['Limit In 12 Months', 'Limit Today'], $shown('limit', 'soon'));
        $list->assertSee('13-year limit: Within 12 months');
        $this->assertSame([today()->toDateString(), 'soon'], [$limitToday->workLimitDate()->toDateString(), $limitToday->workLimitTone()]);
        $list->set('limit', '');
        $this->assertSame(['Held By Clab'], $shown('clab', true));
        $list->assertSee('Held by CLAB');

        Livewire::test(WorkerDetails::class, ['worker' => $limitToday])->assertSee('Reaches the 13-year limit on '.today()->format('d M Y'));
    }

    public function test_a_worker_who_stops_working_leaves_their_outsource_contract(): void
    {
        $c = $this->contractor();
        $gone = $this->worker($c, 'Budi Santoso', ['type' => 'outsource']);
        $renewing = $this->worker($c, 'Agus Wijaya', ['type' => 'outsource']);
        foreach ([$gone, $renewing] as $worker) {
            WorkerContract::create(['contractor_id' => $c->id, 'worker_id' => $worker->id, 'period_months' => 12,
                'starts_at' => today()->subMonths(6), 'ends_at' => today()->subMonths(6)->addYear()->subDay()]);
        }

        foreach (['Runaway' => $gone, 'Renewal In-Progress' => $renewing] as $substatus => $worker) {
            Livewire::actingAs($this->staff())->test(ChangeStatus::class)
                ->call('toggle', $worker->id)->set('newSubstatus', $substatus)->set('reason', 'As reported by the contractor.')
                ->call('reviewSelection')->call('applyChanges');
        }

        $this->assertSame([today()->toDateString(), 'No longer working: Runaway.'], [$gone->contracts()->sole()->ended_at->toDateString(), $gone->contracts()->sole()->end_reason]);
        $this->assertNull($renewing->contracts()->sole()->ended_at);
        // The contract's end is in the Activity Logs
        $this->assertSame([null, 'No longer working: Runaway.'], ActivityLog::where('subject_type', $gone->contracts()->sole()->getMorphClass())
            ->where('subject_id', $gone->contracts()->sole()->id)->where('action', 'updated')->sole()->fields['end_reason']);
    }

    public function test_a_police_report_is_kept_once_and_linked_to_each_worker_set_to_runaway(): void
    {
        Storage::fake();
        $c = $this->contractor();
        $budi = $this->worker($c, 'Budi Santoso', ['permit_expires_at' => today()->subMonths(2)]);
        $agus = $this->worker($c, 'Agus Wijaya', ['permit_expires_at' => today()->subMonths(3)]);
        $this->worker($c, 'Dedi Riyadi', ['permit_expires_at' => today()->subMonths(2)->addDay()]);
        $this->worker($c, 'Eko Prasetyo');

        // A police report is due two months after the permit expired: on the labour list (to export) and here
        $list = Livewire::actingAs($this->staff())->test(Workers::class)->set('reportDue', true)->assertSee('Police report due');
        $this->assertSame(['Agus Wijaya', 'Budi Santoso'], collect($list->instance()->workers->items())->pluck('name')->all());
        $page = Livewire::test(ChangeStatus::class)->set('reportDue', true);
        $this->assertSame(['Agus Wijaya', 'Budi Santoso'], $page->instance()->workers->pluck('name')->all());

        $page->call('togglePage')->set('newSubstatus', 'Runaway')->set('fromPoliceReport', true)->set('reason', 'Permit expired over 2 months; police report lodged.')
            ->call('reviewSelection')->assertHasErrors(['reportFile' => 'required', 'reportNo' => 'required', 'reportDate' => 'required'])
            ->set('reportFile', UploadedFile::fake()->create('laporan polis.pdf', 300, 'application/pdf'))
            ->set('reportNo', 'SENTUL/012345/26')->set('reportDate', today()->toDateString())->set('reportStation', 'IPD Sentul')
            ->call('reviewSelection')->assertHasNoErrors()->assertSee('Will be added to the documents of 2 workers')
            ->call('applyChanges')->assertSee('Added to the documents of 2 workers');

        // Both inactive; the file is kept once and each worker's documents link to it
        $report = PoliceReport::sole();
        $this->assertSame([['inactive', 'Runaway'], ['inactive', 'Runaway']], [[$budi->fresh()->status, $budi->fresh()->substatus], [$agus->fresh()->status, $agus->fresh()->substatus]]);
        $documents = WorkerDocument::where('police_report_id', $report->id)->orderBy('worker_id')->get();
        $this->assertSame([[$budi->id, 'police_report', 1, 'SENTUL/012345/26', $report->path], [$agus->id, 'police_report', 1, 'SENTUL/012345/26', $report->path]],
            $documents->map(fn ($document) => [$document->worker_id, $document->type, $document->sequence, $document->file_no, $document->path])->all());
        $this->assertSame([$report->path], Storage::allFiles('police-reports'));
        Livewire::test(WorkerDetails::class, ['worker' => $budi])->set('tab', 'documents')
            ->assertSee(['Police report', 'SENTUL/012345/26', 'Lodged '.today()->format('d M Y').' at IPD Sentul']);

        // Removing it from one worker keeps the file for the other; it goes with the last link
        Livewire::test(WorkerDetails::class, ['worker' => $budi->fresh()])->call('confirmDelete', $documents[0]->id)->call('deleteDocument');
        Storage::assertExists($report->path);
        Livewire::test(WorkerDetails::class, ['worker' => $agus->fresh()])->call('confirmDelete', $documents[1]->id)->call('deleteDocument');
        Storage::assertMissing($report->path);
    }

    public function test_runaway_is_not_always_from_a_police_report(): void
    {
        Storage::fake();
        $c = $this->contractor();
        $budi = $this->worker($c, 'Budi Santoso');

        // Unticked: no police report asked for, none attached
        $page = Livewire::actingAs($this->staff())->test(ChangeStatus::class)->call('toggle', $budi->id)
            ->set('newSubstatus', 'Runaway')->set('fromPoliceReport', true)
            ->set('newSubstatus', 'Cancel Permit')->assertSet('fromPoliceReport', false)
            ->set('newSubstatus', 'Runaway')->set('reason', 'Did not report to site since 1 Dec.')
            ->call('reviewSelection')->assertHasNoErrors()->assertDontSee('Will be added to the documents');
        $page->call('applyChanges');

        $this->assertSame(['inactive', 'Runaway'], [$budi->fresh()->status, $budi->fresh()->substatus]);
        $this->assertSame([0, 0], [PoliceReport::count(), $budi->documents()->count()]);
    }

    public function test_an_import_from_a_police_report_needs_the_report_and_a_runaway_row(): void
    {
        Storage::fake();
        $c = $this->contractor();
        $budi = $this->worker($c, 'Budi Santoso');
        $agus = $this->worker($c, 'Agus Wijaya');
        $cancelOnly = "Passport no.,Worker name,Substatus,Reason\n{$agus->passport_no},Agus Wijaya,Cancel Permit,The contractor cancelled the permit\n";
        $csv = $cancelOnly."{$budi->passport_no},Budi Santoso,Runaway,Police report lodged\n";
        $report = fn ($page) => $page->set('reportFile', UploadedFile::fake()->create('report.pdf', 100, 'application/pdf'))
            ->set('reportNo', 'SENTUL/012345/26')->set('reportDate', today()->toDateString());

        $page = Livewire::actingAs($this->staff())->test(ChangeStatus::class)->set('mode', 'import')->set('fromPoliceReport', true)
            ->set('file', UploadedFile::fake()->createWithContent('workers.csv', $csv))
            ->call('reviewImport')->assertHasErrors(['reportFile' => 'required'])->assertSet('rows', []);
        $report($page)->set('file', UploadedFile::fake()->createWithContent('workers.csv', $cancelOnly))
            ->call('reviewImport')->assertHasErrors('fromPoliceReport')->assertSet('rows', []);
        $page->set('file', UploadedFile::fake()->createWithContent('workers.csv', $csv))
            ->call('reviewImport')->assertHasNoErrors()->call('applyChanges');

        $this->assertSame(['Runaway', 1], [$budi->fresh()->substatus, $budi->documents()->whereNotNull('police_report_id')->count()]);
        $this->assertSame(['Cancel Permit', 0], [$agus->fresh()->substatus, $agus->documents()->count()]);
    }
}
