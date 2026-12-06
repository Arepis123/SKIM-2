<?php

namespace Tests\Feature;

use App\Livewire\Dashboard;
use App\Models\Contractor;
use App\Models\LocalTransfer;
use App\Models\PermitRenewal;
use App\Models\User;
use App\Models\VdrApplication;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class DashboardTest extends TestCase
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

    private function management(): User
    {
        return User::factory()->create(['name' => 'Siti Management', 'role' => User::ROLE_MANAGEMENT]);
    }

    public function test_dashboard_shows_the_workforce_and_the_three_operations(): void
    {
        $a = $this->contractor(['name' => 'Mega Bina Sdn. Bhd.', 'state' => 'Johor']);
        $b = $this->contractor();
        foreach (range(1, 3) as $i) {
            $a->workerRecords()->create(['name' => "W{$i}", 'passport_no' => "P{$i}", 'nationality' => 'Nepal']);
        }
        $a->workerRecords()->create(['name' => 'Gone', 'passport_no' => 'P9', 'nationality' => 'Nepal', 'status' => 'inactive', 'substatus' => 'Runaway']);

        VdrApplication::create(['contractor_id' => $a->id, 'reference_no' => 'VDR-1', 'workers_count' => 12, 'nationality' => 'Nepal', 'status' => 'completed', 'submitted_at' => today()->subDays(50), 'completed_at' => today()->subDays(5)]);
        VdrApplication::create(['contractor_id' => $a->id, 'reference_no' => 'VDR-2', 'workers_count' => 4, 'nationality' => 'Nepal', 'status' => 'visa_approved', 'submitted_at' => today()->subDays(70)]);
        PermitRenewal::create(['contractor_id' => $b->id, 'reference_no' => 'REN-1', 'workers_count' => 7, 'status' => 'completed', 'submitted_at' => today()->subDays(15), 'completed_at' => today()->subDays(3)]);
        LocalTransfer::create(['from_contractor_id' => $a->id, 'to_contractor_id' => $b->id, 'reference_no' => 'LT-1', 'workers_count' => 2, 'status' => 'requested', 'submitted_at' => today()->subDay()]);

        $this->actingAs($this->management())->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Good')
            ->assertSee('Siti')
            ->assertDontSee('store')
            ->assertSeeInOrder(['Foreign workers on record', '3', 'New workers in', '12', 'Permits renewed', '7', 'Workers transferred', '0'])
            ->assertSee('Worker movement')
            ->assertSeeInOrder(['VDR', '1 open application, 4 workers', 'Visa approved', 'Avg. time', '45 days', 'Over 60 days', '1', 'Oldest open', '70 days'])
            ->assertSeeInOrder(['Permit renewal', '12 days'])
            ->assertSeeInOrder(['Local transfer', '1 open application, 2 workers'])
            ->assertSeeInOrder(['Workers by nationality', 'workers', 'Nepal', '100%'])
            ->assertSeeInOrder(['Workers by state', 'Johor'])
            ->assertSeeInOrder(['Largest contractors', 'Mega Bina Sdn. Bhd.']);
    }

    public function test_period_changes_the_headline_numbers_and_compares_with_the_previous_period(): void
    {
        $c = $this->contractor();
        PermitRenewal::create(['contractor_id' => $c->id, 'reference_no' => 'REN-1', 'workers_count' => 10, 'status' => 'completed', 'submitted_at' => today()->subDays(20), 'completed_at' => today()->subDays(10)]);
        PermitRenewal::create(['contractor_id' => $c->id, 'reference_no' => 'REN-2', 'workers_count' => 8, 'status' => 'completed', 'submitted_at' => today()->subDays(50), 'completed_at' => today()->subDays(40)]);

        $page = Livewire::actingAs($this->management())->test(Dashboard::class);
        $this->assertSame(10, $page->instance()->headline['renewal']['value']);
        $page->assertSee('+25% vs previous 30 days');

        $page->set('range', '90d');
        $this->assertSame(18, $page->instance()->headline['renewal']['value']);
    }
}
