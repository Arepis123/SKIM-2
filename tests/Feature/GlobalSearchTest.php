<?php

namespace Tests\Feature;

use App\Livewire\Contractors\Show;
use App\Livewire\GlobalSearch;
use App\Livewire\Labour\WorkerDetails;
use App\Livewire\Notifications\Index as Notifications;
use App\Models\ApprovalRequest;
use App\Models\Contractor;
use App\Models\LeaveApplication;
use App\Models\LocalTransfer;
use App\Models\User;
use App\Models\Worker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class GlobalSearchTest extends TestCase
{
    use RefreshDatabase;

    private function contractor(string $name, string $clabId): Contractor
    {
        static $n = 0;
        $n++;

        return Contractor::create([
            'clab_id' => $clabId, 'registration_no' => "R{$n}", 'name' => $name, 'ssm_no' => sprintf('2020010%05d', $n),
            'cidb_grade' => 'G5', 'cidb_expires_at' => today()->addYears(2), 'state' => 'Johor', 'hq_city' => 'Johor Bahru',
            'pic_name' => 'PIC', 'phone' => '012', 'workers' => 12, 'status' => 'active', 'registered_at' => today()->subYears(3),
            'membership_status' => 'active', 'membership_expires_at' => today()->addYear(),
        ]);
    }

    private function worker(Contractor $c, string $name, string $passport, array $attributes = []): Worker
    {
        return $c->workerRecords()->create(array_merge([
            'name' => $name, 'passport_no' => $passport, 'nationality' => 'Nepal', 'permit_no' => 'EP'.str_pad(substr(md5($passport), 0, 18), 18, '0'),
            'permit_expires_at' => today()->addYear(), 'passport_expires_at' => today()->addYears(3), 'entered_at' => today()->subYears(2),
        ], $attributes))->fresh();
    }

    private function search(User $user, string $query): array
    {
        return Livewire::actingAs($user)->test(GlobalSearch::class)->set('query', $query)->instance()->groups();
    }

    private function staff(): User
    {
        return User::factory()->create(['role' => User::ROLE_STAFF]);
    }

    private function management(): User
    {
        return User::factory()->create(['role' => User::ROLE_MANAGEMENT]);
    }

    public function test_a_passport_no_finds_the_labour_first_with_what_to_do_next(): void
    {
        $c = $this->contractor('Utara Jaya Contractors Sdn. Bhd.', 'CLAB004899');
        $ram = $this->worker($c, 'Ram Bahadur Rai', 'L9103663');
        $this->worker($c, 'Hari Magar', 'L9103664');
        $moved = $this->worker($c, 'Bishnu Tamang', 'Z2222222', ['old_passport_no' => 'Z1111111']);

        $groups = $this->search($this->staff(), 'l9103663');
        $this->assertSame('labours', $groups[0]['key']);
        $this->assertSame(['Ram Bahadur Rai', 'L9103663 · Utara Jaya Contractors Sdn. Bhd.', 0], [$groups[0]['items'][0]['title'], $groups[0]['items'][0]['meta'], $groups[0]['items'][0]['rank']]);
        $this->assertSame(route('labour.workers.show', $ram), $groups[0]['items'][0]['url']);
        $actions = collect($groups)->firstWhere('key', 'actions')['items'];
        $this->assertSame(['Apply for leave for Ram Bahadur Rai', 'Change status of Ram Bahadur Rai', 'Transfer Ram Bahadur Rai to another contractor'], array_slice(array_column($actions, 'title'), 0, 3));
        $this->assertSame(route('labour.leave', ['apply' => $ram->id]), $actions[0]['url']);
        $this->assertSame(route('local-transfers.create', ['worker' => $ram->id]), $actions[2]['url']);

        // A partial passport no. lists both, by name; an old passport no. and a permit no. find the worker too.
        $this->assertSame(['Hari Magar', 'Ram Bahadur Rai'], array_column($this->search($this->staff(), 'L91036')[0]['items'], 'title'));
        $old = $this->search($this->staff(), 'Z1111111')[0]['items'][0];
        $this->assertSame(['Bishnu Tamang', 'Old passport'], [$old['title'], $old['note']]);
        $this->assertSame('Bishnu Tamang', $this->search($this->staff(), $moved->permit_no)[0]['items'][0]['title']);

        Livewire::actingAs($this->staff())->test(GlobalSearch::class)->set('query', 'L9103663')
            ->assertSeeInOrder(['Labours', 'Ram Bahadur Rai', 'L9103663', 'Hired', 'Actions', 'Apply for leave for Ram Bahadur Rai']);
    }

    public function test_company_name_and_clab_id_find_the_contractor(): void
    {
        $mega = $this->contractor('Mega Bina Sdn. Bhd.', 'CLAB004899');
        $this->contractor('Bina Jaya Enterprise', 'CLAB005197');

        $groups = $this->search($this->staff(), 'clab004899');
        $this->assertSame(['contractors', 'Mega Bina Sdn. Bhd.', 0], [$groups[0]['key'], $groups[0]['items'][0]['title'], $groups[0]['items'][0]['rank']]);
        $this->assertSame('CLAB004899 · Johor · 12 workers', $groups[0]['items'][0]['meta']);
        $this->assertContains('New special pass application for Mega Bina Sdn. Bhd.', array_column(collect($groups)->firstWhere('key', 'actions')['items'], 'title'));

        // The digits alone, a full name, or part of a name.
        $this->assertSame('Mega Bina Sdn. Bhd.', $this->search($this->staff(), '4899')[0]['items'][0]['title']);
        $this->assertSame(0, $this->search($this->staff(), 'mega bina sdn. bhd.')[0]['items'][0]['rank']);
        $this->assertSame(['Bina Jaya Enterprise', 'Mega Bina Sdn. Bhd.'], array_column($this->search($this->staff(), 'bina')[0]['items'], 'title'));
        $this->assertSame(route('contractors.show', $mega), $this->search($this->staff(), 'mega')[0]['items'][0]['url']);
    }

    public function test_more_than_five_matches_link_to_the_full_list(): void
    {
        foreach (range(1, 7) as $i) {
            $this->contractor("Bina Group {$i} Sdn. Bhd.", sprintf('CLAB10%04d', $i));
        }

        $contractors = collect($this->search($this->staff(), 'bina group'))->firstWhere('key', 'contractors');
        $this->assertSame('Contractors · 5 of 7', $contractors['heading']);
        $this->assertSame(['label' => 'See all 7 contractors matching “bina group”', 'url' => route('contractors.index', ['search' => 'bina group'])], $contractors['more']);

        // Management can't open the list: the count only.
        $this->assertNull(collect($this->search($this->management(), 'bina group'))->firstWhere('key', 'contractors')['more']);
    }

    public function test_reference_nos_find_applications(): void
    {
        $c = $this->contractor('Mega Bina Sdn. Bhd.', 'CLAB004899');
        $worker = $this->worker($c, 'Ram Bahadur Rai', 'L9103663');
        $leave = LeaveApplication::create([
            'worker_id' => $worker->id, 'contractor_id' => $c->id, 'reason' => 'Wedding', 'destination' => 'Pokhara', 'leave_from' => today()->addDays(9),
            'return_by' => today()->addDays(30), 'status' => 'pending', 'applied_by' => 'Aida', 'applied_at' => now(),
        ]);
        $leave->assignReferenceNo();
        $application = $c->specialPassApplications()->create(['reason' => 'Court proceedings', 'applied_at' => today(), 'applied_by' => 'Aida']);

        $item = $this->search($this->staff(), $leave->fresh()->reference_no)[0]['items'][0];
        $this->assertSame([$leave->fresh()->reference_no, route('labour.leave', ['view' => $leave->id]), 0], [$item['title'], $item['url'], $item['rank']]);

        $item = $this->search($this->staff(), $application->fresh()->reference_no)[0]['items'][0];
        $this->assertSame(route('contractors.show', ['contractor' => $c->id, 'tab' => 'special-pass', 'application' => $application->id]), $item['url']);

        $transfer = LocalTransfer::create([
            'from_contractor_id' => $c->id, 'to_contractor_id' => $this->contractor('Tiang Utama Bhd.', 'CLAB004900')->id,
            'reference_no' => 'LT-2612-00007', 'workers_count' => 1, 'status' => 'requested', 'submitted_at' => today(),
        ]);
        $item = $this->search($this->staff(), 'LT-2612-00007')[0]['items'][0];
        $this->assertSame(route('local-transfers.show', $transfer), $item['url']);

        // The link opens the application.
        $this->actingAs($this->staff())->get(route('labour.leave', ['view' => $leave->id]))->assertOk()->assertSee($leave->fresh()->reference_no)->assertSee('Pokhara');
    }

    public function test_menus_and_actions_follow_the_role(): void
    {
        $titles = fn (array $groups, string $key) => array_column(collect($groups)->firstWhere('key', $key)['items'] ?? [], 'title');

        $staff = $this->search($this->staff(), 'leave');
        $this->assertSame(['Leave application'], $titles($staff, 'menus'));
        $this->assertSame(['New leave application'], $titles($staff, 'actions'));
        $this->assertSame(['Change Status', 'Change Status'], $titles($this->search($this->staff(), 'change status'), 'menus'));

        $management = $this->search($this->management(), 'a');
        $this->assertNotContains('All labours', $titles($management, 'menus'));
        $this->assertContains('Approval requests', $titles($management, 'menus'));
        $this->assertNull(collect($management)->firstWhere('key', 'actions'));
        $this->assertSame(['Dashboard'], $titles($this->search($this->management(), 'dash'), 'menus'));
    }

    public function test_management_find_labours_contractors_and_approval_requests(): void
    {
        $c = $this->contractor('Mega Bina Sdn. Bhd.', 'CLAB004899');
        $worker = $this->worker($c, 'Ram Bahadur Rai', 'L9103663');
        $leave = LeaveApplication::create([
            'worker_id' => $worker->id, 'contractor_id' => $c->id, 'reason' => 'Wedding', 'destination' => 'Pokhara', 'leave_from' => today()->addDays(9),
            'return_by' => today()->addDays(30), 'status' => 'pending', 'applied_by' => 'Aida', 'applied_at' => now(),
        ]);
        $leave->assignReferenceNo();
        $request = ApprovalRequest::submit($leave, $this->staff());
        $hamid = $this->management();

        $groups = collect($this->search($hamid, 'Ram Bahadur'))->keyBy('key');
        $this->assertSame(route('labour.workers.show', $worker), $groups['labours']['items'][0]['url']);
        $this->assertSame(route('notifications', ['tab' => 'approvals', 'request' => $request->id]), $groups['requests']['items'][0]['url']);
        $this->assertFalse($groups->has('actions'));

        // The link opens the request on the approval list.
        Livewire::withQueryParams(['request' => $request->id])->actingAs($hamid)->test(Notifications::class)
            ->assertSet('tab', 'approvals')->assertSet('requestId', $request->id)->assertSee('Pokhara');
    }

    public function test_recently_viewed_shows_the_last_records_opened(): void
    {
        $user = $this->staff();
        $mega = $this->contractor('Mega Bina Sdn. Bhd.', 'CLAB004899');
        $ram = $this->worker($mega, 'Ram Bahadur Rai', 'L9103663');
        $hari = $this->worker($mega, 'Hari Magar', 'L9103664');

        $this->actingAs($user);
        foreach ([route('contractors.show', $mega), route('labour.workers.show', $hari), route('labour.workers.show', $ram)] as $url) {
            $this->travel(1)->minutes();
            $this->get($url)->assertOk();
        }
        $this->travel(1)->minutes();
        $this->get(route('contractors.show', $mega)); // opened again: back to the top

        $recent = $this->search($user, '')[0];
        $this->assertSame(['Recently viewed', ['Mega Bina Sdn. Bhd.', 'Ram Bahadur Rai', 'Hari Magar']], [$recent['heading'], array_column($recent['items'], 'title')]);

        // A deleted record drops out; others' views are their own.
        $hari->delete();
        $this->assertSame(['Mega Bina Sdn. Bhd.', 'Ram Bahadur Rai'], array_column($this->search($user, '')[0]['items'], 'title'));
        $this->assertNotSame('recent', $this->search($this->staff(), '')[0]['key']);
    }

    public function test_labour_details_is_view_only_for_management(): void
    {
        Storage::fake();
        $c = $this->contractor('Mega Bina Sdn. Bhd.', 'CLAB004899');
        $worker = $this->worker($c, 'Ram Bahadur Rai', 'L9103663');
        Storage::put('worker-documents/x.pdf', 'pdf');
        $document = $worker->documents()->create(['type' => 'permit', 'sequence' => 1, 'file_name' => 'L9103663-PLKS-1.pdf', 'path' => 'worker-documents/x.pdf', 'size' => 3, 'uploaded_by' => 'Aida', 'uploaded_at' => now()]);

        $management = $this->management();
        $page = fn () => Livewire::actingAs($management)->test(WorkerDetails::class, ['worker' => $worker]);

        $page()->assertSee('View only')->assertSee('View contractor')
            ->assertDontSee('Apply for leave')->assertDontSee('Upload photo')->assertDontSeeHtml('wire:submit="save"')
            ->set('tab', 'biodata')->assertDontSeeHtml("wire:click=\"edit('personal')\"")
            ->set('tab', 'documents')->set('docType', 'permit')->assertSee('L9103663-PLKS-1.pdf')
            ->assertDontSeeHtml('confirmDelete(')->assertDontSeeHtml('wire:submit="uploadDocuments"')
            ->call('downloadDocument', $document->id)->assertFileDownloaded('L9103663-PLKS-1.pdf');

        // Whatever the browser sends, nothing changes.
        $page()->call('edit', 'personal')->assertForbidden();
        $page()->set('form.name', 'Changed')->assertForbidden();
        $page()->call('deleteDocument')->assertForbidden();
        $page()->call('uploadDocuments')->assertForbidden();
        $page()->call('_startUpload', 'photo', [['name' => 'me.jpg', 'size' => 10, 'type' => 'image/jpeg']], false)->assertForbidden();
        $page()->call('_finishUpload', 'photo', ['me.jpg'], false)->assertForbidden();
        $this->assertSame(['Ram Bahadur Rai', 1, 0], [$worker->fresh()->name, $worker->documents()->count(), $worker->documents()->where('type', 'photo')->count()]);

        // Staff still edit.
        Livewire::actingAs($this->staff())->test(WorkerDetails::class, ['worker' => $worker])->call('edit', 'personal')->assertOk()->assertSet('section', 'personal');
    }

    public function test_contractor_details_is_view_only_for_management(): void
    {
        $c = $this->contractor('Mega Bina Sdn. Bhd.', 'CLAB004899');
        $c->update(['email' => 'admin@megabina.example', 'membership_expires_at' => today()->addDays(20)]);
        $application = $c->specialPassApplications()->create(['reason' => 'Court proceedings', 'applied_at' => today(), 'applied_by' => 'Aida']);

        $management = $this->management();
        $page = fn () => Livewire::actingAs($management)->test(Show::class, ['contractor' => $c]);

        $page()->assertSee('View only')
            ->set('tab', 'status')->assertDontSee('Change status')
            ->set('tab', 'membership')->assertDontSee('Send renewal email')
            ->set('tab', 'special-pass')->assertDontSee('New application')->assertDontSee('Upload approval letter')->assertDontSeeHtml('cancelApplication(')
            ->call('viewApplication', $application->id)->assertSet('viewingApplication', $application->id)
            ->set('tab', 'workers')->call('sortWorkers', 'nationality')->set('workerSearch', 'x')
            ->set('tab', 'documents')->assertDontSee('Upload document')->assertDontSeeHtml('wire:submit="uploadDocument"');

        $page()->call('sendRenewalEmail')->assertForbidden();
        $page()->call('cancelApplication', $application->id)->assertForbidden();
        $page()->call('uploadDocument')->assertForbidden();
        $page()->set('documentName', 'x')->assertForbidden();
        $this->assertFalse($application->fresh()->cancelled);

        // The breadcrumb doesn't link to All contractors, which Management can't open.
        $this->actingAs($this->management())->get(route('contractors.show', $c))->assertOk()
            ->assertDontSee('href="'.route('contractors.index').'"', false);
    }
}
