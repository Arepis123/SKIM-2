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
use Illuminate\Support\Js;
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

    /** @param  list<string>|null  $modules  those Super Admin ticked: none yet by default */
    private function management(?array $modules = null): User
    {
        return User::factory()->create(['role' => User::ROLE_MANAGEMENT, 'modules' => $modules]);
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
        $this->assertSame(route('labour.leave.create', ['worker' => $ram->id]), $actions[0]['url']);
        $this->assertSame(route('local-transfers.create', ['worker' => $ram->id]), $actions[2]['url']);

        // A partial passport no. lists both, by name; an old passport no. and a permit no. find the worker too.
        $this->assertSame(['Hari Magar', 'Ram Bahadur Rai'], array_column($this->search($this->staff(), 'L91036')[0]['items'], 'title'));
        $old = $this->search($this->staff(), 'Z1111111')[0]['items'][0];
        $this->assertSame(['Bishnu Tamang', 'Old passport'], [$old['title'], $old['note']]);
        // A passport before that, kept among the past passports, finds them too, ranked with the old passport no.
        $moved->pastPassports()->create(['passport_no' => 'Z0000001']);
        $past = $this->search($this->staff(), 'z0000001')[0]['items'];
        $this->assertSame([['Bishnu Tamang', 'Old passport', 1]], array_map(fn (array $item) => [$item['title'], $item['note'], $item['rank']], $past));
        $this->assertSame(['Bishnu Tamang'], array_column($this->search($this->staff(), 'Z000000')[0]['items'], 'title'));
        $this->assertSame('Bishnu Tamang', $this->search($this->staff(), $moved->permit_no)[0]['items'][0]['title']);

        Livewire::actingAs($this->staff())->test(GlobalSearch::class)->set('query', 'L9103663')
            ->assertSeeInOrder(['Labours', 'Ram Bahadur Rai', 'L9103663', 'Hired', 'Actions', 'Apply for leave for Ram Bahadur Rai']);

        // Back through VDR, they have a new record: that one first, and what to do next is for it, whatever the names
        $new = $this->worker($c, 'Ram Bahadur Rai', 'L9103663');
        $ram->update(['name' => 'Ram Bahadur', 'status' => 'inactive', 'substatus' => 'Com/Deported', 'came_back_as_id' => $new->id]);
        $groups = collect($this->search($this->staff(), 'L9103663'))->keyBy('key');
        $this->assertSame([$new->id, $ram->id], array_column($groups['labours']['items'], 'id'));
        $this->assertSame(route('labour.leave.create', ['worker' => $new->id]), $groups['actions']['items'][0]['url']);

        // On a new passport since: by the one before, still on the old record, the new one comes first too
        Worker::replacing('Edit Worker', fn () => $new->update(['passport_no' => 'L7777777']));
        $groups = collect($this->search($this->staff(), 'L9103663'))->keyBy('key');
        $this->assertSame([$new->id, $ram->id], array_column($groups['labours']['items'], 'id'));
        $this->assertSame(route('labour.leave.create', ['worker' => $new->id]), $groups['actions']['items'][0]['url']);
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

    public function test_choosing_a_result_opens_its_page(): void
    {
        $mega = $this->contractor('Mega Bina Sdn. Bhd.', 'CLAB004899');
        foreach (range(1, 6) as $i) {
            $this->contractor("Mega Group {$i} Sdn. Bhd.", sprintf('CLAB20%04d', $i));
        }

        $html = html_entity_decode(Livewire::actingAs($this->staff())->test(GlobalSearch::class)->set('query', 'mega')->html(), ENT_QUOTES);

        $this->assertStringNotContainsString('@js(', $html);
        $this->assertStringContainsString('Livewire.navigate('.Js::from(route('contractors.show', $mega)).')', $html);
        $this->assertStringContainsString('Livewire.navigate('.Js::from(route('contractors.index', ['search' => 'mega'])).')', $html);
    }

    public function test_more_than_five_matches_link_to_the_full_list(): void
    {
        foreach (range(1, 7) as $i) {
            $this->contractor("Bina Group {$i} Sdn. Bhd.", sprintf('CLAB10%04d', $i));
        }

        $contractors = collect($this->search($this->staff(), 'bina group'))->firstWhere('key', 'contractors');
        $this->assertSame('Contractors · 5 of 7', $contractors['heading']);
        $this->assertSame(['label' => 'See all 7 contractors matching “bina group”', 'url' => route('contractors.index', ['search' => 'bina group'])], $contractors['more']);

        // Management find contractors only when they open Contractor, and then as staff do.
        $this->assertNull(collect($this->search($this->management(), 'bina group'))->firstWhere('key', 'contractors'));
        $this->assertSame($contractors, collect($this->search($this->management(['contractor']), 'bina group'))->firstWhere('key', 'contractors'));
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
        $this->assertSame(['Leave Application'], $titles($staff, 'menus'));
        $this->assertSame(['New leave application'], $titles($staff, 'actions'));
        $this->assertSame(['New PLKS renewal'], $titles($this->search($this->staff(), 'new plks renewal'), 'actions'));
        $this->assertSame(['Change Status', 'Change Status'], $titles($this->search($this->staff(), 'change status'), 'menus'));

        $management = $this->search($this->management(), 'a');
        $this->assertNotContains('All Labours', $titles($management, 'menus'));
        $this->assertContains('Approval Requests', $titles($management, 'menus'));
        $this->assertContains('My Requests', $titles($this->search($this->staff(), 'requests'), 'menus'));
        $this->assertNull(collect($management)->firstWhere('key', 'actions'));
        $this->assertSame(['Dashboard'], $titles($this->search($this->management(), 'dash'), 'menus'));

        // With Labour ticked, Management have its menus and actions too.
        $labour = $this->search($this->management(['labour']), 'leave');
        $this->assertSame(['Leave Application'], $titles($labour, 'menus'));
        $this->assertSame(['New leave application'], $titles($labour, 'actions'));
    }

    public function test_the_ceo_and_whoever_has_a_hand_in_an_approval_request_find_it(): void
    {
        $c = $this->contractor('Mega Bina Sdn. Bhd.', 'CLAB004899');
        $worker = $this->worker($c, 'Ram Bahadur Rai', 'L9103663');
        $leave = LeaveApplication::create([
            'worker_id' => $worker->id, 'contractor_id' => $c->id, 'reason' => 'Wedding', 'destination' => 'Pokhara', 'leave_from' => today()->addDays(9),
            'return_by' => today()->addDays(30), 'status' => 'pending', 'applied_by' => 'Aida', 'applied_at' => now(),
        ]);
        $leave->assignReferenceNo();
        $aida = $this->staff();
        $request = ApprovalRequest::send($leave, $aida);
        $hamid = User::factory()->ceo()->create(['modules' => ['labour']]);

        $groups = collect($this->search($hamid, 'Ram Bahadur'))->keyBy('key');
        $this->assertSame(route('labour.workers.show', $worker), $groups['labours']['items'][0]['url']);
        $this->assertSame(route('notifications', ['tab' => 'approvals', 'request' => $request->id]), $groups['requests']['items'][0]['url']);
        $this->assertSame(['Pending', 'amber'], $groups['requests']['items'][0]['badge']);

        // Whoever asked finds it too, with where it waits; Management with no hand in it don't.
        $this->assertSame(['Pending CEO', 'amber'], collect($this->search($aida, 'Ram Bahadur'))->keyBy('key')['requests']['items'][0]['badge']);
        $this->assertSame([], collect($this->search($this->management(), 'Ram Bahadur'))->pluck('key')->all());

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

    public function test_labour_and_contractor_details_open_for_management_who_open_the_module_as_they_do_for_staff(): void
    {
        $c = $this->contractor('Mega Bina Sdn. Bhd.', 'CLAB004899');
        $worker = $this->worker($c, 'Ram Bahadur Rai', 'L9103663');

        // Without the module: no page, by link either.
        $this->actingAs($this->management())->get(route('labour.workers.show', $worker))->assertForbidden();
        $this->get(route('contractors.show', $c))->assertForbidden();

        // With it: the same page staff have, actions and all.
        $management = $this->management(['contractor', 'labour']);
        Livewire::actingAs($management)->test(WorkerDetails::class, ['worker' => $worker])
            ->assertSee('Apply for leave')->assertSee('Change status')->assertDontSee('View only');
        Livewire::actingAs($management)->test(Show::class, ['contractor' => $c])
            ->set('tab', 'status')->assertSee('Change status')->assertDontSee('View only');
        $this->actingAs($management)->get(route('labour.workers.edit', $worker))->assertOk();
        $this->get(route('contractors.show', $c))->assertOk()->assertSee('href="'.route('contractors.index').'"', false);
    }

    public function test_the_search_shortcut_follows_the_keyboard(): void
    {
        $this->actingAs($this->staff());

        $this->withHeader('User-Agent', 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 Chrome/131.0 Safari/537.36')
            ->get(route('home'))
            ->assertSee('⌘K')->assertSee('keydown.cmd.k.document', false)
            ->assertDontSee('Ctrl K')->assertDontSee('keydown.ctrl.k', false);

        $this->withHeader('User-Agent', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/131.0 Safari/537.36')
            ->get(route('home'))
            ->assertSee('Ctrl K')->assertSee('keydown.ctrl.k.document', false)
            ->assertDontSee('⌘K')->assertDontSee('keydown.cmd.k', false);
    }
}
