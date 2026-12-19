<?php

namespace Tests\Feature;

use App\Livewire\Contractors\EditContractor;
use App\Models\Contractor;
use App\Models\User;
use App\Support\PhoneNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

class EditContractorTest extends TestCase
{
    use RefreshDatabase;

    private function contractor(): Contractor
    {
        $contractor = Contractor::create([
            'clab_id' => 'CLAB005001', 'registration_no' => 'CLAB-2026-00001', 'name' => 'Bina Jaya Sdn. Bhd.', 'ssm_no' => '202001012345',
            'email' => 'office@binajaya.example.test', 'pic_name' => 'Ahmad Faizal', 'phone' => '+60123456789',
            'address_line_1' => 'No. 18, Jalan Perusahaan 2', 'postcode' => '40000', 'hq_city' => 'Shah Alam', 'state' => 'Selangor',
            'cidb_grade' => 'G3', 'cidb_specializations' => ['B04'], 'cidb_expires_at' => now()->addYear(),
            'workers' => 10, 'status' => 'active', 'membership_status' => 'active', 'registered_at' => '2026-01-01',
        ]);
        $contractor->directors()->create(['name' => 'Lim Wei Ming', 'ic_no' => '800101-14-5678', 'phone' => '+60121112222', 'email' => 'lim@binajaya.example.test']);
        $contractor->directors()->create(['name' => 'Siti Aminah', 'ic_no' => '850505-10-1234', 'phone' => '+60133334444', 'email' => 'siti@binajaya.example.test']);

        return $contractor;
    }

    private function edit(Contractor $contractor): Testable
    {
        return Livewire::actingAs(User::factory()->create())->test(EditContractor::class, ['contractor' => $contractor]);
    }

    public function test_edit_contractor_is_in_actions_for_those_who_edit_contractors(): void
    {
        $contractor = $this->contractor();

        $this->actingAs(User::factory()->create())->get(route('contractors.show', $contractor))
            ->assertSee(['Edit contractor', route('contractors.edit', $contractor)]);
        $this->get(route('contractors.edit', $contractor))->assertOk()
            ->assertSeeInOrder(['Edit contractor', 'Bina Jaya Sdn. Bhd.', 'CLAB005001', 'Company', 'Address', 'CIDB', 'Directors', 'Lim Wei Ming']);

        // View only in Contractor: neither
        $this->actingAs(User::factory()->create(['view_only_modules' => ['contractor']]));
        $this->get(route('contractors.show', $contractor))->assertOk()->assertDontSee('Edit contractor');
        $this->get(route('contractors.edit', $contractor))->assertForbidden();

        // CLAB's own record isn't a contractor: nothing to edit
        $this->actingAs(User::factory()->create());
        $clab = Contractor::clab();
        $this->get(route('contractors.show', $clab))->assertOk()->assertDontSee('Edit contractor');
        $this->get(route('contractors.edit', $clab))->assertNotFound();
    }

    public function test_company_address_and_cidb_changes_are_listed_to_confirm_then_saved(): void
    {
        $contractor = $this->contractor();

        // The PIC phone (typed the local way: kept international), postcode and a specialization meant, the company name
        // changed by accident: all listed, nothing saved yet.
        $page = $this->edit($contractor)
            ->set('form.name', 'Bina Jaya Sdn Bhd')->set('form.phone', '012-999 8888')->set('form.postcode', '40100')
            ->set('form.cidb_specializations', ['CE21', 'B04'])->set('form.ssm_no', ' 202001012345 ')
            ->call('review')
            ->assertHasNoErrors()
            ->assertDispatched('modal-show', name: 'confirm-changes');
        $this->assertSame('Bina Jaya Sdn. Bhd.', $contractor->fresh()->name);
        $this->assertSame([
            'company' => ['title' => 'Company', 'changes' => [
                'name' => ['label' => 'Company name', 'before' => 'Bina Jaya Sdn. Bhd.', 'after' => 'Bina Jaya Sdn Bhd', 'follows' => null],
                'phone' => ['label' => 'PIC phone', 'before' => '+60123456789', 'after' => '+60129998888', 'follows' => null],
            ]],
            'address' => ['title' => 'Address', 'changes' => [
                'postcode' => ['label' => 'Postcode', 'before' => '40000', 'after' => '40100', 'follows' => null],
            ]],
            'cidb' => ['title' => 'CIDB', 'changes' => [
                'cidb_specializations' => ['label' => 'Specializations', 'before' => 'B04 – General Building Works', 'after' => 'B04 – General Building Works, CE21 – General Civil Engineering Works', 'follows' => null],
                'cidb_categories' => ['label' => 'CIDB category', 'before' => 'Building', 'after' => 'Building, Civil Engineering', 'follows' => 'Follows the specializations.'],
            ]],
        ], $page->instance()->changeList);

        $page->call('undo', 'name')->assertSet('form.name', 'Bina Jaya Sdn. Bhd.')->assertNotDispatched('modal-close')
            ->call('submit')->assertRedirect(route('contractors.show', $contractor))->assertSet('done', true);

        $this->assertSame('3 sections updated: Company, Address, CIDB.', session('toast'));
        $contractor->refresh();
        $this->assertSame(['Bina Jaya Sdn. Bhd.', '+60129998888', '40100', ['B04', 'CE21']], [$contractor->name, $contractor->phone, $contractor->postcode, $contractor->cidb_specializations]);
    }

    public function test_directors_added_changed_and_removed_are_each_listed_then_saved(): void
    {
        $contractor = $this->contractor();
        [$lim, $siti] = $contractor->directors;

        // Lim's phone changed, Siti removed, a director added (a passport no. for his IC, saved in capitals), and a row added but left blank
        $page = $this->edit($contractor)
            ->set('form.directors.0.phone', '012-555 6666')
            ->call('removeDirector', 'd'.$siti->id)
            ->call('addDirector')->call('addDirector');
        $added = $page->get('form.directors.1.key');
        $page->set('form.directors.1.name', 'Rajesh Kumar')->set('form.directors.1.ic_no', 'k1234567')
            ->call('review')->assertHasNoErrors();

        $this->assertSame(['directors' => ['title' => 'Directors', 'changes' => [
            "directors.d{$lim->id}.phone" => ['label' => 'Lim Wei Ming · Phone', 'before' => '+60121112222', 'after' => '+60125556666', 'follows' => null],
            "directors.d{$siti->id}" => ['label' => 'Removed', 'before' => 'Siti Aminah · 850505-10-1234 · +60133334444 · siti@binajaya.example.test', 'after' => null, 'follows' => null],
            "directors.{$added}" => ['label' => 'Added', 'before' => null, 'after' => 'Rajesh Kumar · K1234567', 'follows' => null],
        ]]], $page->instance()->changeList);
        $this->assertCount(2, $page->get('form.directors'), 'the blank row is dropped');

        // Undo the removal: Siti comes back, in her place
        $page->call('undo', 'directors.d'.$siti->id)->assertSet('form.directors.1.name', 'Siti Aminah')
            ->call('submit')->assertHasNoErrors();

        $this->assertSame('Directors updated.', session('toast'));
        $this->assertSame([
            ['Lim Wei Ming', '800101-14-5678', '+60125556666'],
            ['Siti Aminah', '850505-10-1234', '+60133334444'],
            ['Rajesh Kumar', 'K1234567', null],
        ], $contractor->directors()->get()->map(fn ($d) => [$d->name, $d->ic_no, $d->phone])->all());
    }

    public function test_the_list_opens_only_for_changes_that_pass(): void
    {
        $contractor = $this->contractor();

        $this->edit($contractor)->set('form.email', 'not an email')->set('form.postcode', '400')->call('review')
            ->assertHasErrors(['form.email', 'form.postcode'])->assertNotDispatched('modal-show');

        // A phone must be one full number: not a part of one, nor two in one
        $this->edit($contractor)->set('form.phone', '12345')->set('form.directors.0.phone', '012-111 2222 / 03-5555 6666')->call('review')
            ->assertHasErrors(['form.phone' => 'regex', 'form.directors.0.phone' => 'regex'])->assertSee(PhoneNumber::MESSAGE)
            ->assertNotDispatched('modal-show');

        // A director needs a name and IC no., and two can't share one
        $this->edit($contractor)->call('addDirector')->set('form.directors.2.name', 'Rajesh Kumar')->call('review')
            ->assertHasErrors('form.directors.2.ic_no')->assertNotDispatched('modal-show')
            ->set('form.directors.2.ic_no', '800101-14-5678')->call('review')
            ->assertHasErrors('form.directors.2.ic_no')->assertSee('Two directors have this IC no.');

        // Nothing changed (a blank director row isn't a change): back to the details page
        $this->edit($contractor)->call('addDirector')->call('review')
            ->assertRedirect(route('contractors.show', $contractor))->assertSet('done', true);
        $this->assertSame('Nothing changed.', session('toast'));
        $this->assertSame(2, $contractor->directors()->count());
    }
}
