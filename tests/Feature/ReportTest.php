<?php

namespace Tests\Feature;

use App\Livewire\Reports\Index;
use App\Models\ActivityLog;
use App\Models\Contractor;
use App\Models\PermitRenewal;
use App\Models\Receipt;
use App\Models\Recruiter;
use App\Models\User;
use App\Models\VdrBatch;
use App\Models\VdrBiodata;
use App\Models\VdrQuota;
use App\Models\VdrWorkorder;
use App\Models\Worker;
use Carbon\Carbon;
use Database\Factories\ReceiptFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

class ReportTest extends TestCase
{
    use RefreshDatabase;

    private function contractor(string $name, array $attributes = []): Contractor
    {
        static $n = 0;
        $n++;

        return Contractor::create(array_merge([
            'clab_id' => sprintf('CLAB%06d', $n), 'registration_no' => "R{$n}", 'name' => $name, 'ssm_no' => "S{$n}",
            'cidb_grade' => 'G5', 'cidb_expires_at' => today()->addYear(), 'state' => 'Selangor', 'hq_city' => 'Shah Alam',
            'pic_name' => 'Encik Izzat', 'phone' => '0123456789', 'workers' => 0, 'status' => 'active',
            'membership_status' => 'active', 'membership_expires_at' => today()->addYear(), 'registered_at' => '2026-01-01',
        ], $attributes));
    }

    private function worker(Contractor $contractor, string $name, array $attributes = []): Worker
    {
        static $n = 0;
        $n++;

        return $contractor->workerRecords()->create(array_merge([
            'name' => $name, 'passport_no' => sprintf('A%07d', $n), 'nationality' => 'Nepal',
            'permit_expires_at' => today()->addYear(), 'passport_expires_at' => today()->addYears(3), 'entered_at' => today()->subYears(2),
        ], $attributes))->fresh(); // the database defaults: active, Hired, normal
    }

    /** The report's rows as exported for Excel: its column names first. */
    private function exported(Testable $page): array
    {
        ob_start();
        $page->instance()->export()->sendContent();

        return array_map(fn (string $line) => str_getcsv($line, escape: ''), array_values(array_filter(explode("\n", substr(ob_get_clean(), 3))))); // after the UTF-8 mark for Excel
    }

    /** A chart's rows on the Visualisation tab. */
    private function chartRows(Testable $page, int $chart = 0): array
    {
        return $page->instance()->definition()->charts()[$chart]['rows'];
    }

    /** The report's figures, by label. */
    private function figures(Testable $page): array
    {
        return array_column($page->instance()->definition()->summary(), 'value', 'label');
    }

    public function test_each_user_sees_only_the_reports_of_the_modules_they_open(): void
    {
        $labour = User::factory()->create(['modules' => ['labour', 'vdr']]);

        // The modules they open, in menu order, each with its reports by code; the first one's listed first
        $this->actingAs($labour)->get(route('reports.index'))->assertOk()
            ->assertSeeInOrder(['Labour reports', 'LB01', 'Worker headcount', 'LB02', 'Permit and passport expiry', 'VDR reports', 'VD01', 'VDR quota usage'])
            ->assertDontSee('Membership and CIDB expiry')->assertDontSee('PLKS renewal results')->assertSee('Pick a report');
        Livewire::actingAs($labour)->test(Index::class)->assertViewHas('current', 'labour');
        Livewire::withQueryParams(['module' => 'vdr'])->actingAs($labour)->test(Index::class)->assertViewHas('current', 'vdr');
        Livewire::withQueryParams(['module' => 'vdr'])->actingAs($labour)->test(Index::class, ['report' => 'worker-headcount'])->assertViewHas('current', 'labour'); // the open report's
        $this->get(route('reports.index', ['module' => 'contractor']))->assertForbidden();
        $this->get(route('reports.index', ['module' => 'local-transfer']))->assertNotFound(); // no reports yet
        $this->get(route('reports.index', ['module' => 'nonsense']))->assertNotFound();

        $this->get(route('reports.index', 'worker-headcount'))->assertOk()->assertSee('Data shown for')
            ->assertSee('href="'.route('reports.index', ['module' => 'labour']).'"', false); // back to its module's reports
        $this->get(route('reports.index', 'membership-cidb-expiry'))->assertForbidden();
        $this->get(route('reports.print', 'plks-renewals'))->assertForbidden();
        $this->get(route('reports.index', 'no-such-report'))->assertNotFound();
        $this->get(route('home'))->assertSee('href="'.route('reports.index').'"', false);

        // Taken away while the report is open: its next request is refused
        $page = Livewire::actingAs($labour)->test(Index::class, ['report' => 'worker-headcount']);
        $labour->update(['modules' => ['vdr']]);
        $page->set('filters.group', 'nationality')->assertForbidden();

        $this->actingAs(User::factory()->create(['role' => User::ROLE_MANAGEMENT]))->get(route('reports.index'))->assertOk()
            ->assertSee('No reports for you yet')->assertDontSee('LB01');
    }

    public function test_worker_headcount_counts_active_workers_by_contractor_nationality_or_substatus(): void
    {
        $mega = $this->contractor('Mega Bina Sdn. Bhd.');
        $jaya = $this->contractor('Jaya Teguh Sdn. Bhd.');
        $this->worker($mega, 'Aung Min');
        $this->worker($mega, 'Rahim Uddin', ['nationality' => 'Bangladesh']);
        $this->worker($mega, 'Zaw Lin', ['type' => 'outsource', 'nationality' => 'Bangladesh']);
        $this->worker($mega, 'Hla Win', ['status' => 'inactive', 'substatus' => 'Runaway']);
        $this->worker($jaya, 'Ko Ko', ['substatus' => 'Renewal In-Progress']);
        $this->worker(Contractor::clab(), 'Soe Naing'); // CLAB holds them: counted under CLAB

        $page = Livewire::actingAs(User::factory()->create())->test(Index::class, ['report' => 'worker-headcount']);
        $this->assertSame([
            ['CLAB ID', 'Contractor', 'Normal', 'Outsource', 'Total'],
            [$mega->clab_id, 'Mega Bina Sdn. Bhd.', '2', '1', '3'],
            [Contractor::CLAB_ID, 'CLAB', '1', '0', '1'], // the largest first, then by name
            [$jaya->clab_id, 'Jaya Teguh Sdn. Bhd.', '1', '0', '1'],
        ], $this->exported($page));
        $this->assertSame(['Active workers' => 5, 'Normal' => 4, 'Outsource' => 1, 'Contractors' => 3], $this->figures($page));
        $page->set('tab', 'charts')->assertSee('By contractor')->assertDontSee('Showing 1 to');
        $this->assertSame(['label' => 'Mega Bina Sdn. Bhd.', 'title' => 'Mega Bina Sdn. Bhd.', 'normal' => 2, 'outsource' => 1], $this->chartRows($page)[0]);
        $this->assertCount(3, $this->chartRows($page));
        $page->set('tab', 'rows')->assertSet('tab', 'table'); // not a tab: the Report tab

        $page->set('filters.group', 'nationality');
        $this->assertSame([['Nationality', 'Normal', 'Outsource', 'Total'], ['Nepal', '3', '0', '3'], ['Bangladesh', '1', '1', '2']], $this->exported($page));

        $page->set('filters.group', 'substatus');
        $this->assertSame([['Substatus', 'Normal', 'Outsource', 'Total'], ['Hired', '3', '1', '4'], ['Renewal In-Progress', '1', '0', '1']], $this->exported($page));

        $page->set('filters.group', 'passport_no')->assertSet('filters.group', 'contractor'); // not a choice: back to the default
    }

    public function test_permit_and_passport_expiry_lists_active_workers_expired_or_expiring_soonest_first(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20 10:00')); // so the chart's months are known
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $passportSoon = $this->worker($contractor, 'Rahim Uddin', ['passport_expires_at' => today()->addDays(20)]);
        $permitExpired = $this->worker($contractor, 'Aung Min', ['permit_expires_at' => today()->subDays(5)]);
        $this->worker($contractor, 'Zaw Lin', ['permit_expires_at' => today()->addDays(80), 'type' => 'outsource']);
        $this->worker($contractor, 'Ko Ko'); // a year and more away
        $this->worker($contractor, 'Hla Win', ['permit_expires_at' => today()->subDays(5), 'status' => 'inactive', 'substatus' => 'Runaway']);

        $page = Livewire::actingAs(User::factory()->create())->test(Index::class, ['report' => 'permit-passport-expiry'])
            ->assertSee('Active workers, permit or passport expired or expiring within 60 days');
        $rows = $this->exported($page);
        $this->assertSame(['Name', 'Passport no.', 'Contractor', 'Nationality', 'Type', 'Permit expires', 'Passport expires'], $rows[0]);
        $this->assertSame(
            ['Aung Min', $permitExpired->passport_no, 'Mega Bina Sdn. Bhd.', 'Nepal', 'Normal', today()->subDays(5)->format('Y-m-d'), today()->addYears(3)->format('Y-m-d')],
            $rows[1]);
        $this->assertSame(['Rahim Uddin', $passportSoon->passport_no], array_slice($rows[2], 0, 2));
        $this->assertCount(3, $rows);
        $this->assertSame(['Permit expired' => 1, 'Permit within 60 days' => 0, 'Passport expired' => 0, 'Passport within 60 days' => 1], $this->figures($page));
        $this->assertSame([ // already expired, then each month to 18 Feb, 60 days on
            ['label' => 'Expired', 'title' => 'Already expired', 'permit' => 1, 'passport' => 0],
            ['label' => 'Dec 2026', 'title' => 'Expiring in December 2026', 'permit' => 0, 'passport' => 0],
            ['label' => 'Jan 2027', 'title' => 'Expiring in January 2027', 'permit' => 0, 'passport' => 1],
            ['label' => 'Feb 2027', 'title' => 'Expiring in February 2027, to 18 Feb', 'permit' => 0, 'passport' => 0],
        ], $this->chartRows($page));
        $page->set('tab', 'charts')->assertSee('When they expire');

        $page->set('filters.within', '90');
        $this->assertSame(['Aung Min', 'Rahim Uddin', 'Zaw Lin'], array_column(array_slice($this->exported($page), 1), 0));

        $page->set('filters.type', 'outsource')->assertSee('Active Outsource workers');
        $this->assertSame(['Zaw Lin'], array_column(array_slice($this->exported($page), 1), 0));

        $page->set('filters.type', 'all')->set('filters.document', 'passport')->set('filters.within', 'expired');
        $this->assertCount(1, $this->exported($page)); // nobody's passport has expired
        $this->assertSame(['Passport expired' => 0], $this->figures($page));

        $page->set('filters.document', 'permit')->assertSee('How long ago they expired');
        $this->assertSame(['label' => 'Under a month ago', 'title' => 'Expired in the last month', 'permit' => 1], $this->chartRows($page)[4]);
        $this->assertSame(['permit'], array_keys($page->instance()->definition()->charts()[0]['series']));
    }

    public function test_membership_and_cidb_expiry_lists_contractors_with_their_active_workers(): void
    {
        $lapsed = $this->contractor('Mega Bina Sdn. Bhd.', ['membership_expires_at' => today()->subDays(3)]);
        $cidbSoon = $this->contractor('Jaya Teguh Sdn. Bhd.', ['cidb_expires_at' => today()->addDays(30), 'cidb_grade' => 'G7']);
        $this->contractor('Sentosa Maju Sdn. Bhd.');
        $this->contractor('Suspended Sdn. Bhd.', ['status' => 'suspended', 'membership_expires_at' => today()->subYear()]);
        $this->worker($lapsed, 'Aung Min');
        $this->worker($lapsed, 'Rahim Uddin');
        $this->worker($lapsed, 'Hla Win', ['status' => 'inactive', 'substatus' => 'Runaway']);

        $page = Livewire::actingAs(User::factory()->create(['modules' => ['contractor']]))->test(Index::class, ['report' => 'membership-cidb-expiry']);
        $this->assertSame([
            ['CLAB ID', 'Contractor', 'Status', 'Membership expires', 'CIDB grade', 'CIDB expires', 'Active workers'],
            [$lapsed->clab_id, 'Mega Bina Sdn. Bhd.', 'Active', today()->subDays(3)->format('Y-m-d'), 'G5', today()->addYear()->format('Y-m-d'), '2'],
            [$cidbSoon->clab_id, 'Jaya Teguh Sdn. Bhd.', 'Active', today()->addYear()->format('Y-m-d'), 'G7', today()->addDays(30)->format('Y-m-d'), '0'],
        ], $this->exported($page));
        $this->assertSame(['Membership expired' => 1, 'Membership within 60 days' => 0, 'CIDB expired' => 0, 'CIDB within 60 days' => 1], $this->figures($page));

        $this->assertSame(['label' => 'Expired', 'title' => 'Already expired', 'membership' => 1, 'cidb' => 0], $this->chartRows($page)[0]);
        $this->assertSame(1, array_sum(array_column($this->chartRows($page), 'cidb'))); // expiring in 30 days

        $page->set('filters.status', 'all');
        $this->assertSame(['Suspended Sdn. Bhd.', 'Mega Bina Sdn. Bhd.', 'Jaya Teguh Sdn. Bhd.'], array_column(array_slice($this->exported($page), 1), 1));
    }

    public function test_plks_renewal_results_show_each_worker_jim_decided_on_in_the_days_chosen(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20 10:00')); // the results below fall in this year, which it shows at first
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $workers = [$this->worker($contractor, 'Aung Min'), $this->worker($contractor, 'Rahim Uddin'), $this->worker($contractor, 'Ko Ko')];
        $counter = PermitRenewal::create([
            'workorder_no' => PermitRenewal::nextWorkorderNo(today()), 'contractor_id' => $contractor->id, 'branch' => 'KL', 'status' => 'completed',
            'submitted_at' => today()->subDays(30), 'created_by' => 'Nurul Nadia', 'sender_name' => 'Encik Izzat', 'sender_phone' => '012',
        ]);
        $counter->addWorkers($workers);
        [$aung, $rahim, $koKo] = $counter->workers()->orderBy('id')->get()->all();
        $aung->update(['outcome' => 'renewed', 'jim_submitted_at' => today()->subDays(20), 'jim_received_at' => today()->subDays(10)]);
        $rahim->update(['outcome' => 'not_renewed', 'outcome_note' => 'Senarai Syak', 'jim_submitted_at' => today()->subDays(20), 'jim_received_at' => today()->subDays(4)]);
        $koKo->update(['outcome' => 'renewed', 'jim_submitted_at' => today()->subYears(2), 'jim_received_at' => today()->subYears(2)]); // before this year

        $eclab = PermitRenewal::create([
            'workorder_no' => PermitRenewal::nextWorkorderNo(today()), 'eclab_no' => 'eCLAB-2921', 'contractor_id' => $contractor->id, 'branch' => 'KL',
            'status' => 'completed', 'submitted_at' => today()->subDays(12), 'created_by' => 'e-CLAB', 'sender_name' => 'Encik Izzat', 'sender_phone' => '012',
        ]);
        $eclab->addWorkers([$this->worker($contractor, 'Zaw Lin')]);
        $eclab->workers()->update(['outcome' => 'renewed', 'jim_submitted_at' => today()->subDays(8), 'jim_received_at' => today()->subDays(2)]);

        $page = Livewire::actingAs(User::factory()->create(['modules' => ['renewal']]))->test(Index::class, ['report' => 'plks-renewals'])
            ->assertSee("Workers, JIM's result ".today()->startOfYear()->format('d M Y').' to '.today()->format('d M Y'));
        $rows = $this->exported($page);
        $this->assertSame(['Zaw Lin', 'Rahim Uddin', 'Aung Min'], array_column(array_slice($rows, 1), 0)); // the latest result first
        $this->assertSame(
            ['Rahim Uddin', $workers[1]->passport_no, 'Mega Bina Sdn. Bhd.', $counter->workorder_no, 'Normal/PLKS', 'Counter',
                today()->subDays(30)->format('Y-m-d'), today()->subDays(20)->format('Y-m-d'), today()->subDays(4)->format('Y-m-d'), '26', 'Not renewed', 'Senarai Syak'],
            $rows[2]);
        $this->assertSame('e-CLAB', $rows[1][5]);
        $page->assertSeeHtml('Workers, JIM&#039;s result 01 Jan 2026 to 20 Dec 2026') // still escaped
            ->assertSeeHtml('from the counter and <span class="report-nowrap">e-CLAB</span>'); // kept on one line
        $this->assertSame([
            'Workers' => 3, 'Renewed' => '2 (67%)', 'Not renewed' => 1,
            'Applied to result, on average' => '18.7 days', // 10, 20 and 26 days from the application
            'At JIM, on average' => '10.7 days', // 6, 10 and 16 days there
        ], $this->figures($page));

        $months = $this->chartRows($page);
        $this->assertCount(12, $months); // January to December
        $this->assertSame(['month' => '2026-12-01', 'renewed' => 2, 'not_renewed' => 1], end($months));
        $this->assertSame(['month' => '2026-01-01', 'renewed' => 0, 'not_renewed' => 0], $months[0]);
        $this->assertSame([['month' => '2026-12-01', 'days' => 18.7]], $this->chartRows($page, 1)); // only months with results
        $page->set('tab', 'charts')->assertSee("JIM's results each month")->assertSee("Days to JIM's result");

        $page->set('filters.via', 'counter')->set('filters.outcome', 'renewed');
        $this->assertSame(['Aung Min'], array_column(array_slice($this->exported($page), 1), 0));

        $page->set('filters.period', null)->assertSee("JIM's result at any time"); // cleared: any time
        $this->assertSame(['Aung Min', 'Ko Ko'], array_column(array_slice($this->exported($page), 1), 0));
    }

    public function test_vdr_quota_usage_shows_places_used_left_and_lost_to_expiry(): void
    {
        $contractor = $this->contractor('Mmiit Resources');
        $workorder = VdrWorkorder::create(['contractor_id' => $contractor->id, 'workorder_no' => VdrWorkorder::nextWorkorderNo(today()), 'submitted_at' => today()->subMonth()]);
        $workorder->quota()->create(['approval_no' => 'KDN/CLIENT/1', 'approved_count' => 5, 'approved_at' => today()->subMonths(2), 'expires_at' => today()->addMonths(6)]);
        $batch = $workorder->batches()->create([
            'batch_no' => VdrBatch::nextBatchNo(), 'status' => 'submitted', 'country' => 'Indonesia', 'branch' => 'KL', 'submitted_at' => today()->subDays(10),
            'attending_officer' => 'Nurul Nadia', 'sender_name' => 'Encik Izzat', 'sender_phone' => '0123456789',
        ]);
        $batch->addWorkers(collect(['Agus Alwi', 'Muhammad Zaeni'])->map(fn (string $name, int $i) => VdrBiodata::create([
            'reference_no' => 'BIO-26-0000'.$i, 'type' => 'clab', 'name' => $name, 'passport_no' => 'C000000'.$i, 'nationality' => 'Indonesia',
            'recruiter_id' => Recruiter::named('PT Cahaya Karya Nusantara', 'Indonesia')->id, 'received_at' => today()->subWeek(),
        ]))->all());
        VdrQuota::create(['kind' => 'clab', 'type' => 'clab', 'approval_no' => 'KDN/CLAB/1', 'approved_count' => 10, 'approved_at' => today()->subYear(), 'expires_at' => today()->subDay()]);

        $page = Livewire::actingAs(User::factory()->create(['modules' => ['vdr']]))->test(Index::class, ['report' => 'vdr-quota-usage']);
        $this->assertSame([
            ['Approval no.', 'Quota', 'For whom', 'Workorder', 'Approved', 'Used', 'Left', 'Used %', 'Expires', 'Places'],
            ['KDN/CLAB/1', 'CLAB', 'Any contractor', '', '10', '0', '10', '0%', today()->subDay()->format('Y-m-d'), 'Expired'],
            ['KDN/CLIENT/1', 'Client', 'Mmiit Resources', $workorder->workorder_no, '5', '2', '3', '40%', today()->addMonths(6)->format('Y-m-d'), 'Places left'],
        ], $this->exported($page));
        $this->assertSame(['Quotas' => 2, 'Places approved' => 15, 'Used' => 2, 'Left' => 3, 'Lost to expiry' => 10], $this->figures($page));

        $this->assertSame([
            ['label' => 'CLAB', 'title' => 'CLAB quotas', 'used' => 0, 'left' => 0, 'lost' => 10],
            ['label' => 'Client', 'title' => 'Client quotas', 'used' => 2, 'left' => 3, 'lost' => 0],
        ], $this->chartRows($page));
        $page->set('tab', 'charts')->assertSee('Places on each kind of quota');

        $page->set('filters.kind', 'client');
        $this->assertSame(['KDN/CLIENT/1'], array_column(array_slice($this->exported($page), 1), 0));
    }

    public function test_payments_received_lists_a_days_receipts_for_the_payment_types_picked(): void
    {
        $this->travelTo('2026-12-28 10:00');
        $of = fn (int $number, string $type, string $on, array $fees): ReceiptFactory => Receipt::factory()->paying($fees)->state(['number' => $number, 'payment_type' => $type, 'received_on' => $on, 'received_from' => "Payer {$number}"]);
        $of(3, 'fomema', '2026-12-28', ['fomema_medical' => [200.50], 'fomema_processing' => [20, 1.60]])->create();
        $of(2, 'sicw', '2026-12-28', ['sicw_class' => [1040]])->create();
        $of(4, 'sicw', '2026-12-28', ['sicw_class' => [999]])->cancelled()->create();
        $of(1, 'fomema', '2026-12-26', ['fomema_medical' => [100]])->create();
        $staff = User::factory()->create(['modules' => ['finance']]);

        // Today's, in the order issued; a cancelled one has no amounts, so the columns add up to the figures
        $page = Livewire::actingAs($staff)->test(Index::class, ['report' => 'daily-receipts'])->assertSee('28 Dec 2026, all payment types')->assertSee('1,040.00');
        $rows = $this->exported($page);
        $this->assertSame(['Receipt no.', 'Date', 'Received from', 'Payment type', 'Amount (RM)', 'SST (RM)', 'Total (RM)', 'Status'], array_values(array_intersect_key($rows[0], array_flip($shown = [0, 1, 2, 3, 4, 5, 6, 7]))));
        $this->assertSame([
            ['OR000002-KL', '2026-12-28', 'Payer 2', 'SICW', '1040', '0', '1040', 'Issued'],
            ['OR000003-KL', '2026-12-28', 'Payer 3', 'Fomema', '220.5', '1.6', '222.1', 'Issued'],
            ['OR000004-KL', '2026-12-28', 'Payer 4', 'SICW', '', '', '', 'Cancelled'],
        ], array_map(fn (array $row): array => array_values(array_intersect_key($row, array_flip($shown))), array_slice($rows, 1)));
        $this->assertSame(['Receipts issued' => 2, 'Before service tax' => 'RM 1,260.50', 'Service tax' => 'RM 1.60', 'Total received' => 'RM 1,262.10', 'Cancelled' => 1], $this->figures($page));
        $this->assertSame(['SICW' => 1040.0, 'Fomema' => 222.1], array_column($this->chartRows($page), 'total', 'label'));

        // Several payment types at once, for more days: a day without receipts is a gap in the chart
        $page->set('filters.period', ['start' => '2026-12-26', 'end' => '2026-12-28'])->set('filters.types', ['fomema', 'cancel_permit', 'nonsense'])
            ->assertSet('filters.types', ['cancel_permit', 'fomema'])->assertSee('Payer 1')->assertSee('Payer 3')->assertDontSee('Payer 2');
        $this->assertSame(['26 Dec' => 100.0, '27 Dec' => 0.0, '28 Dec' => 222.1], array_column($this->chartRows($page, 1), 'total', 'label'));
        $this->get($page->instance()->printUrl())->assertOk()->assertSeeInOrder(['Cancel Permit, Fomema', 'Payer 1', 'Payer 3', 'FN01'])->assertDontSee('Payer 2');

        // A discount has its own column only when there is one
        $this->assertNotContains('Discount (RM)', $rows[0]);
        $of(5, 'sicw', '2026-12-28', ['sicw_class' => [100]])->create(['discount' => 10, 'total' => 90]);
        $page->set('filters.types', ['sicw']);
        $this->assertSame(['Discount (RM)' => '10', 'Total (RM)' => '90'], array_intersect_key(array_combine($this->exported($page)[0], $this->exported($page)[3]), ['Discount (RM)' => 0, 'Total (RM)' => 0]));
        $this->assertSame('RM 1,130.00', $this->figures($page)['Total received']);

        $page->set('filters.types', [])->set('filters.status', 'cancelled')->assertSee('Payer 4')->assertDontSee('Payer 3');
        $this->assertSame(['Receipts issued' => 0, 'Total received' => 'RM 0.00', 'Cancelled' => 1], array_intersect_key($this->figures($page), ['Receipts issued' => 0, 'Total received' => 0, 'Cancelled' => 0]));
    }

    public function test_reports_are_exported_and_printed_with_their_filters_and_logged(): void
    {
        $contractor = $this->contractor('Mega Bina Sdn. Bhd.');
        $this->worker($contractor, 'Aung Min');
        $this->worker($contractor, 'Rahim Uddin', ['nationality' => 'Bangladesh']);
        $staff = User::factory()->create(['modules' => ['labour']]);

        $page = Livewire::actingAs($staff)->test(Index::class, ['report' => 'worker-headcount'])->set('filters.group', 'nationality');
        $this->exported($page);
        $this->assertSame('Worker headcount (LB01): 2 rows (CSV), Active workers, as of '.today()->format('d M Y').', by nationality', ActivityLog::where('action', 'exported')->latest('id')->value('description'));

        $this->actingAs($staff)->get($page->instance()->printUrl())->assertOk()
            ->assertSeeInOrder(['Worker headcount', 'Data shown for', 'by nationality', 'No.', 'Nationality', 'Normal', '1', 'Bangladesh', '2', 'Nepal', 'Report code', 'LB01'])
            ->assertDontSee('Mega Bina Sdn. Bhd.');
        $this->assertSame('Worker headcount (LB01): 2 rows (printed), Active workers, as of '.today()->format('d M Y').', by nationality', ActivityLog::where('action', 'exported')->latest('id')->value('description'));

        $this->get(route('reports.print', ['report' => 'worker-headcount', 'filters' => ['group' => 'nonsense']]))->assertOk()
            ->assertSee('by contractor')->assertSee('Mega Bina Sdn. Bhd.');
    }
}
