<?php

namespace Tests\Feature;

use App\Livewire\Dashboard;
use App\Models\Contractor;
use App\Models\LocalTransfer;
use App\Models\PermitRenewal;
use App\Models\Recruiter;
use App\Models\User;
use App\Models\VdrBatch;
use App\Models\VdrWorkorder;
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

    /** A completed PLKS renewal: $renewed permits renewed by JIM, of $renewed + $notRenewed workers. */
    private function completedRenewal(Contractor $contractor, int $renewed, int $submittedDaysAgo, int $completedDaysAgo, int $notRenewed = 0): PermitRenewal
    {
        return PermitRenewal::create([
            'workorder_no' => PermitRenewal::nextWorkorderNo(today()), 'contractor_id' => $contractor->id, 'branch' => 'KL', 'status' => 'completed',
            'submitted_at' => today()->subDays($submittedDaysAgo), 'completed_at' => today()->subDays($completedDaysAgo),
            'person_in_charge' => 'Nurul', 'created_by' => 'Nurul', 'sender_name' => 'PIC', 'sender_phone' => '012',
            'workers_count' => $renewed + $notRenewed, 'renewed_count' => $renewed,
        ]);
    }

    /** A VDR batch of $workers workers ($ptm of them did not turn up), registered $daysAgo days ago. */
    private function vdrBatch(Contractor $contractor, string $status, int $workers, int $ptm, int $daysAgo, ?int $completedDaysAgo = null): VdrBatch
    {
        $workorder = VdrWorkorder::create(['contractor_id' => $contractor->id, 'workorder_no' => VdrWorkorder::nextWorkorderNo(today()), 'submitted_at' => today()->subDays($daysAgo)]);
        $batch = $workorder->batches()->create([
            'batch_no' => VdrBatch::nextBatchNo(), 'status' => $status, 'country' => 'Nepal', 'branch' => 'KL', 'submitted_at' => today()->subDays($daysAgo),
            'completed_at' => $completedDaysAgo === null ? null : today()->subDays($completedDaysAgo),
            'person_in_charge' => 'Nurul', 'sender_name' => 'PIC', 'sender_phone' => '012',
        ]);
        foreach (range(1, $workers) as $i) {
            $batch->workers()->create(['name' => "Worker {$i}", 'passport_no' => "B{$batch->id}-{$i}", 'nationality' => 'Nepal', 'recruiter_id' => Recruiter::named('Agency')->id, 'biodata_type' => 'clab', 'is_ptm' => $i <= $ptm]);
        }

        return $batch;
    }

    public function test_dashboard_shows_the_workforce_and_the_three_operations(): void
    {
        $a = $this->contractor(['name' => 'Mega Bina Sdn. Bhd.', 'state' => 'Johor']);
        $b = $this->contractor();
        foreach (range(1, 3) as $i) {
            $a->workerRecords()->create(['name' => "W{$i}", 'passport_no' => "P{$i}", 'nationality' => 'Nepal']);
        }
        $a->workerRecords()->create(['name' => 'Gone', 'passport_no' => 'P9', 'nationality' => 'Nepal', 'status' => 'inactive', 'substatus' => 'Runaway']);

        // A finished VDR batch counts the workers who came, not the one who did not turn up (PTM)
        $this->vdrBatch($a, 'completed', workers: 5, ptm: 1, daysAgo: 50, completedDaysAgo: 5);
        $this->vdrBatch($a, 'visa_approved', workers: 3, ptm: 0, daysAgo: 100);
        // A renewal counts the permits JIM renewed, not the worker JIM did not renew
        $this->completedRenewal($b, renewed: 7, submittedDaysAgo: 15, completedDaysAgo: 3, notRenewed: 1);
        LocalTransfer::create(['from_contractor_id' => $a->id, 'to_contractor_id' => $b->id, 'reference_no' => 'LT-1', 'workers_count' => 2, 'status' => 'requested', 'submitted_at' => today()->subDay()]);

        $this->actingAs($this->management())->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Good')
            ->assertSee('Siti')
            ->assertDontSee('store')
            ->assertSeeInOrder(['Foreign workers on record', '3', 'New workers in', '4', 'Permits renewed', '7', 'Workers transferred', '0'])
            ->assertSee('Worker movement')
            ->assertSeeInOrder(['VDR', '1 open application, 3 workers', 'Calling Visa approved', 'Avg. time', '45 days', 'Over 90 days', '1', 'Oldest open', '100 days'])
            ->assertSeeInOrder(['Permit renewal', '12 days'])
            ->assertSeeInOrder(['Local transfer', '1 open application, 2 workers'])
            ->assertSeeInOrder(['Workers by nationality', 'workers', 'Nepal', '100%'])
            ->assertSeeInOrder(['Workers by state', 'Johor'])
            ->assertSeeInOrder(['Largest contractors', 'Mega Bina Sdn. Bhd.']);
    }

    public function test_period_changes_the_headline_numbers_and_compares_with_the_previous_period(): void
    {
        $c = $this->contractor();
        $this->completedRenewal($c, renewed: 10, submittedDaysAgo: 20, completedDaysAgo: 10);
        $this->completedRenewal($c, renewed: 8, submittedDaysAgo: 50, completedDaysAgo: 40);

        $page = Livewire::actingAs($this->management())->test(Dashboard::class);
        $this->assertSame(10, $page->instance()->headline['renewal']['value']);
        $page->assertSee('+25% vs previous 30 days');

        $page->set('range', '90d');
        $this->assertSame(18, $page->instance()->headline['renewal']['value']);
    }
}
