<?php

namespace Tests\Feature;

use App\Livewire\Labour\ChangeStatus;
use App\Livewire\Labour\EditWorker;
use App\Livewire\Labour\LeaveApplications;
use App\Livewire\Labour\UploadWorkerDocuments;
use App\Livewire\Vdr\Batches\Show as BatchShow;
use App\Livewire\Vdr\Batches\UploadWorkers;
use App\Livewire\Vdr\Batches\WorkerForm;
use App\Livewire\Vdr\Workorders\Show as WorkorderShow;
use App\Models\ActivityLog;
use App\Models\Contractor;
use App\Models\LeaveApplication;
use App\Models\PermitRenewal;
use App\Models\Recruiter;
use App\Models\User;
use App\Models\VdrBatch;
use App\Models\VdrBatchWorker;
use App\Models\VdrWorkorder;
use App\Models\Worker;
use App\Models\WorkerContract;
use App\Support\VdrBiodata;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** The workers of a VDR batch: keyed in or uploaded while it is a draft, on a passport no one else has. */
class VdrBatchWorkersTest extends TestCase
{
    use RefreshDatabase;

    private function signIn(array $attributes = []): User
    {
        $user = User::factory()->create(['role' => User::ROLE_STAFF, ...$attributes]);
        $this->actingAs($user);

        return $user;
    }

    private function contractor(array $attributes = []): Contractor
    {
        static $n = 0;
        $n++;

        return Contractor::create([
            'clab_id' => sprintf('CLAB0077%02d', $n), 'registration_no' => "R{$n}", 'name' => "Bina Jaya {$n} Sdn. Bhd.", 'ssm_no' => "S{$n}",
            'cidb_grade' => 'G5', 'cidb_expires_at' => today()->addYear(), 'state' => 'Johor', 'hq_city' => 'Johor Bahru', 'pic_name' => 'PIC',
            'phone' => '+60123456789', 'email' => 'office@example.com', 'workers' => 0, 'status' => 'active', 'membership_status' => 'active',
            'membership_expires_at' => today()->addYear(), 'registered_at' => '2026-01-01', ...$attributes,
        ]);
    }

    /** @return array<string, string> a worker's details, enough to be added under a workorder for Normal workers */
    private function details(array $changes = []): array
    {
        return [
            'name' => 'Budi Santoso', 'passport_no' => 'C1234567', 'passport_issue_place' => 'Surabaya', 'passport_expires_at' => today()->addYears(4)->toDateString(), 'gender' => 'M',
            'date_of_birth' => today()->subYears(30)->toDateString(), 'place_of_birth' => 'Surabaya', 'biodata_type' => 'clab', 'trade' => 'GW',
            'recruiter_id' => (string) Recruiter::named('PT Cahaya', 'Indonesia')->id, 'salary' => '1700', ...$changes,
        ];
    }

    /** A batch at $status under a new workorder with 10 places, of $workers (details()). */
    private function batch(string $status = 'draft', array $workers = [], string $country = 'Indonesia', string $type = 'normal'): VdrBatch
    {
        $workorder = VdrWorkorder::create([
            'contractor_id' => $this->contractor()->id, 'worker_type' => $type, 'workorder_no' => VdrWorkorder::nextWorkorderNo(today()),
            'submitted_at' => today()->subMonth(), 'created_by' => 'Aida',
        ]);
        $workorder->quota()->create(['approval_no' => 'KSM/1', 'approved_count' => 10, 'approved_at' => today()->subMonth(), 'expires_at' => today()->addMonths(11)]);
        $batch = $workorder->batches()->create([
            'batch_no' => VdrBatch::nextBatchNo(), 'status' => $status, 'country' => $country, 'branch' => 'KL',
            'submitted_at' => today(), 'sender_name' => 'Izzat', 'sender_phone' => '+60123456789',
        ]);
        $batch->workers()->createMany(array_map(fn (array $worker): array => [...$worker, 'nationality' => $country], $workers));

        return $batch;
    }

    private function worker(string $passportNo, array $attributes = []): Worker
    {
        return $this->contractor()->workerRecords()->create(['name' => 'Ram Bahadur Rai', 'passport_no' => $passportNo, 'nationality' => 'Nepal', ...$attributes])->fresh();
    }

    /** The approved leave $worker is away on since $daysAgo days ago, to return $returnInDays days from today. */
    private function leave(Worker $worker, int $daysAgo, int $returnInDays): LeaveApplication
    {
        static $n = 0;
        $n++;

        return LeaveApplication::create([
            'worker_id' => $worker->id, 'contractor_id' => $worker->contractor_id, 'reference_no' => sprintf('LV-2609-%05d', $n), 'reason' => 'Family matters', 'destination' => 'Kathmandu',
            'leave_from' => today()->subDays($daysAgo), 'return_by' => today()->addDays($returnInDays), 'status' => 'approved', 'applied_by' => 'Aida', 'applied_at' => now()->subDays($daysAgo + 9),
            'worker_away_at' => now()->subDays($daysAgo), 'worker_substatus_before' => 'Hired',
        ]);
    }

    /** Ram, back through VDR on $passportNo and handed over today: his new record in Labour. */
    private function comeBack(string $passportNo): Worker
    {
        $batch = $this->batch('arrived', [$this->details(['name' => 'Ram Bahadur Rai', 'passport_no' => $passportNo])], 'Nepal');
        $batch->workers()->update(['cv_printed_at' => today()->subWeek(), 'entry_date' => today()->subDay()]);
        $batch->fresh()->handOver(auth()->user(), today(), $batch->workers()->pluck('id')->all());

        return $batch->workers()->sole()->labourWorker;
    }

    /** The Add Worker page of a draft batch, a new one unless $batch is given, with $details keyed in; or $worker's own, changed to them. */
    private function fill(array $details, ?VdrBatch $batch = null, ?VdrBatchWorker $worker = null): Testable
    {
        $page = Livewire::test(WorkerForm::class, array_filter(['batch' => $batch ?? $this->batch(), 'worker' => $worker]));
        foreach ($details as $column => $value) {
            $page->set("form.{$column}", $value);
        }

        return $page;
    }

    /** A CSV file of $rows, under the headings the form has. */
    private function file(array $rows, string $headings = 'Name,PASSPORT NO,Place of issue,Passport Expiry,Sex,DOB,Place of Birth,Biodata,Trade,Recruiter,Salary,Country'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('workers.csv', implode("\n", [$headings, ...$rows]));
    }

    /** A row of file(), good unless $changes say otherwise. */
    private function row(string $name, string $passport, array $changes = []): string
    {
        return implode(',', [...[
            'name' => $name, 'passport' => $passport, 'issued' => 'Surabaya', 'expiry' => today()->addYears(3)->format('d/m/Y'), 'gender' => 'male', 'born' => '5/8/1995',
            'birthplace' => 'Surabaya', 'biodata' => 'clab', 'trade' => 'gw', 'recruiter' => 'pt cahaya', 'salary' => 'RM1700', 'country' => 'INDONESIA',
        ], ...$changes]);
    }

    public function test_workers_are_keyed_in_one_after_another(): void
    {
        $this->signIn();
        $batch = $this->batch();

        $page = $this->fill($this->details(['name' => ' Budi  Santoso ', 'passport_no' => ' c 1234567 ', 'home_address' => 'Jalan Merdeka 12']), $batch)
            ->call('saveAndAddAnother')->assertHasNoErrors()->assertNoRedirect();
        $budi = $batch->workers()->sole();
        $this->assertSame(['Budi Santoso', 'C1234567', 'Indonesia', 'clab', 'Surabaya', 'GW', '1700.00', 'Jalan Merdeka 12'],
            [$budi->name, $budi->passport_no, $budi->nationality, $budi->biodata_type, $budi->place_of_birth, $budi->trade, $budi->salary, $budi->home_address]);

        // What the next one usually has too stays filled in; what is theirs alone does not
        $page->assertSet('form.name', '')->assertSet('form.passport_no', '')->assertSet('form.home_address', '')
            ->assertSet('form.biodata_type', 'clab')->assertSet('form.trade', 'GW')->assertSet('form.recruiter_id', (string) $budi->recruiter_id)->assertSet('form.salary', '1700')
            ->assertSee('9 of 10 places left in the quota');
        foreach (array_diff_key($this->details(['name' => 'Agus Wijaya', 'passport_no' => 'C7654321']), array_flip(['biodata_type', 'trade', 'recruiter_id', 'salary'])) as $column => $value) {
            $page->set("form.{$column}", $value);
        }
        $page->call('submit')->assertHasNoErrors()->assertRedirect(route('vdr.batches.show', $batch));
        $this->assertSame(['Budi Santoso', 'Agus Wijaya'], $batch->workers()->orderBy('id')->pluck('name')->all());
        $this->assertSame("Added Agus Wijaya to batch {$batch->batch_no}. 8 places left in the quota.", session('toast'));
    }

    public function test_the_six_biodata_types_are_three_for_normal_and_three_for_outsource_workorders(): void
    {
        $this->signIn();
        $normal = $this->batch();
        $outsource = $this->batch(type: 'outsource');
        $this->assertSame([['clab', 'clab_iv', 'own'], ['clab_outsource', 'clab_iv_outsource', 'own_outsource']],
            [array_keys(VdrBiodata::typesFor($normal->workorder)), array_keys(VdrBiodata::typesFor($outsource->workorder))]);

        $this->fill([], $normal)->assertSee(['CLAB BIO (IV)', 'OWN BIO'])->assertDontSee('OWN BIO – Outsource');
        $this->fill([], $outsource)->assertSee(['CLAB BIO – Outsource', 'CLAB BIO (IV) – Outsource', 'OWN BIO – Outsource']);
        $this->fill($this->details(['biodata_type' => 'own_outsource']), $normal)->call('submit')
            ->assertHasErrors('form.biodata_type')->assertSee('Under this workorder the biodata type is CLAB BIO, CLAB BIO (IV) or OWN BIO.');

        // Any contractor's batch can have CLAB's biodata, interviewed or not
        $this->fill($this->details(['biodata_type' => 'clab_iv']), $normal)->call('submit')->assertHasNoErrors();
        $this->fill($this->details(['biodata_type' => 'own', 'passport_no' => 'C2222222', 'recruiter_id' => '']), $normal)->call('submit')->assertHasNoErrors();
        $this->fill($this->details(['biodata_type' => 'clab_iv_outsource', 'passport_no' => 'C3333333']), $outsource)->call('submit')->assertHasNoErrors();
        foreach ([[$normal, 'CLAB BIO (IV) 1 · OWN BIO 1'], [$outsource, 'CLAB BIO (IV) – Outsource 1']] as [$batch, $counts]) {
            Livewire::test(BatchShow::class, ['batch' => $batch->fresh()])->assertSee($counts);
            Livewire::test(WorkorderShow::class, ['workorder' => $batch->workorder])->assertSee($counts);
        }
    }

    public function test_what_legacy_left_blank_for_outsource_workers_may_be_here_too(): void
    {
        $this->signIn();
        $blank = ['passport_issue_place' => '', 'salary' => '', 'recruiter_id' => ''];

        $this->fill($this->details($blank))->call('submit')->assertHasErrors(['form.passport_issue_place', 'form.salary', 'form.recruiter_id']);
        $this->fill($this->details(['biodata_type' => 'own'] + $blank))->call('submit')->assertHasErrors(['form.passport_issue_place', 'form.salary'])->assertHasNoErrors('form.recruiter_id');
        $this->fill($this->details(['biodata_type' => 'clab_outsource'] + $blank), $this->batch(type: 'outsource'))->call('submit')->assertHasNoErrors();
    }

    /**
     * On 1 December 2026: written out, as a provider runs before the app's timezone is set.
     *
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function wrongDetails(): array
    {
        return [
            'no name' => [['name' => ''], 'name'],
            'no place of birth' => [['place_of_birth' => ''], 'place_of_birth'],
            'no biodata type' => [['biodata_type' => ''], 'biodata_type'],
            'under 18' => [['date_of_birth' => '2008-12-02'], 'date_of_birth'],
            'an expired passport' => [['passport_expires_at' => '2026-12-01'], 'passport_expires_at'],
            'a trade not on the list' => [['trade' => 'ZZ'], 'trade'],
            'no trade' => [['trade' => ''], 'trade'],
            'a recruiter not on the list' => [['recruiter_id' => '999'], 'recruiter_id'],
        ];
    }

    #[DataProvider('wrongDetails')]
    public function test_details_a_worker_cannot_have(array $wrong, string $column): void
    {
        $this->travelTo('2026-12-01 10:00');
        $this->signIn();

        $this->fill($this->details($wrong))->call('submit')->assertHasErrors("form.{$column}");
        $this->assertSame(0, VdrBatchWorker::count());
    }

    public function test_a_passport_no_is_one_persons(): void
    {
        $this->signIn();
        $batch = $this->batch(workers: [$this->details()]);
        $this->worker('N1111111');
        $this->worker('N2222222', ['status' => 'inactive', 'substatus' => 'Runaway']);

        $page = $this->fill($this->details(['name' => 'Agus Wijaya', 'passport_no' => 'c1234567']))->call('submit')->assertHasErrors('form.passport_no');
        $this->assertSame("Budi Santoso has this passport no. already, in batch {$batch->batch_no}.", $page->errors()->first('form.passport_no'));

        $page->set('form.passport_no', 'N1111111')->call('submit')->assertHasErrors('form.passport_no');
        $this->assertMatchesRegularExpression('/^Ram Bahadur Rai has this passport no\\. in Labour, still at Bina Jaya \d+ Sdn\\. Bhd\\. \(active\)\\.$/', $page->errors()->first('form.passport_no'));

        // No longer active: they may come back, and staff are told
        $page->set('form.passport_no', 'N2222222')->assertSee('was in Labour before: Ram Bahadur Rai')
            ->call('submit')->assertHasNoErrors();
        $this->assertStringContainsString('was in Labour before: Ram Bahadur Rai, Runaway.', session('toast'));
    }

    public function test_someone_away_on_leave_or_in_a_renewal_has_not_left(): void
    {
        $this->signIn();
        $away = $this->worker('N3333333', ['status' => 'inactive', 'substatus' => LeaveApplication::AWAY_SUBSTATUS]);
        $leave = $this->leave($away, 5, 0);
        $renewed = $this->worker('N4444444', ['status' => 'inactive', 'substatus' => PermitRenewal::IN_PROGRESS_SUBSTATUS]);
        $renewal = PermitRenewal::create(['workorder_no' => '1/12/26', 'contractor_id' => $renewed->contractor_id, 'branch' => 'KL', 'status' => 'submitted',
            'submitted_at' => today()->subDays(9), 'created_by' => 'Aida', 'sender_name' => 'Izzat', 'sender_phone' => '012']);
        $renewal->addWorkers([$renewed]);
        $refused = fn (string $passportNo): ?string => $this->fill($this->details(['passport_no' => $passportNo]))->assertDontSee('was in Labour before')
            ->call('submit')->errors()->first('form.passport_no');

        $this->assertStringContainsString('(on leave until '.today()->format('d M Y').')', $refused('N3333333'));
        $this->assertStringContainsString('(in a permit renewal)', $refused('N4444444'));
        $this->assertSame(0, VdrBatchWorker::count());

        // Not back from leave by its return date, or not renewed: coming back through VDR is one way left
        $this->travel(1)->days();
        $renewal->workers()->update(['outcome' => 'not_renewed']);
        foreach (['N3333333', 'N4444444'] as $passportNo) {
            $this->fill($this->details(['passport_no' => $passportNo]))->assertSee('was in Labour before')->call('submit')->assertHasNoErrors();
        }

        // Someone who will not come back from their leave has left already
        $leave->update(['return_by' => today()->addDays(9)]);
        VdrBatchWorker::query()->delete();
        $away->update(['substatus' => 'Runaway']);
        $this->fill($this->details(['passport_no' => 'N3333333']))->call('submit')->assertHasNoErrors();
    }

    public function test_a_worker_skim_brought_in_can_be_applied_for_again_once_they_have_left(): void
    {
        $this->signIn();
        $batch = $this->batch('completed', [$this->details()]);
        $labour = $this->worker('C1234567', ['name' => 'Budi Santoso', 'status' => 'active']);
        $batch->workers()->sole()->update(['entry_date' => today()->subYear(), 'handed_over_at' => today()->subYear(), 'worker_id' => $labour->id]);
        $again = fn () => $this->fill($this->details())->call('submit');

        // Not while they are active in Labour, even on another passport by now
        $again()->assertHasErrors('form.passport_no');
        $labour->update(['passport_no' => 'C8888888']);
        $again()->assertHasErrors('form.passport_no');

        $labour->update(['passport_no' => 'C1234567', 'status' => 'inactive', 'substatus' => 'Com/Deported']);
        $again()->assertHasNoErrors();

        // Once is enough: they are in a batch again now
        $this->assertStringContainsString('in batch '.VdrBatch::has('workers')->max('batch_no').'.', $again()->assertHasErrors('form.passport_no')->errors()->first('form.passport_no'));
    }

    /** @return array<string, array{0: string, 1?: array<string, mixed>, 2?: array<string, mixed>, 3?: bool}> the batch's status, with what else on it and on the worker, and whether they can be */
    public static function thoseWhoNeverCame(): array
    {
        return [
            'waiting for a visa' => ['submitted', [], [], false],
            'did not turn up' => ['arrived', [], ['is_ptm' => true]],
            'the batch closed' => ['closed'],
            'the batch refused by FWCMS' => ['rejected'],
            'rejected in approval, its places given back' => ['rejected_in_approval', ['places_released_at' => '2026-12-01 09:00:00']],
            'rejected in approval, its places kept' => ['rejected_in_approval', [], [], false],
        ];
    }

    #[DataProvider('thoseWhoNeverCame')]
    public function test_someone_who_never_came_can_be_applied_for_again(string $status, array $onBatch = [], array $onWorker = [], bool $again = true): void
    {
        $this->signIn();
        $batch = $this->batch($status, [$this->details($onWorker)]);
        $batch->update($onBatch);

        $page = $this->fill($this->details())->call('submit');
        $again ? $page->assertHasNoErrors() : $page->assertHasErrors('form.passport_no');
    }

    public function test_the_old_record_of_someone_who_came_back_stays_inactive(): void
    {
        $this->signIn();
        $old = $this->worker('N5555555', ['status' => 'inactive', 'substatus' => LeaveApplication::AWAY_SUBSTATUS, 'permit_expires_at' => today()->subMonth()]);
        $notBack = $this->leave($old, 90, -60);
        $batch = $this->batch('visa_approved', [$this->details(['name' => 'Ram Bahadur Rai', 'passport_no' => 'N5555555'])], 'Nepal');
        $batch->workers()->update(['cv_printed_at' => today()->subDays(3)]);
        $worker = $batch->workers()->sole();
        $return = function () use ($notBack): string {
            Livewire::test(LeaveApplications::class)->call('act', $notBack->id, 'return')->call('markReturned')->assertHasNoErrors();

            return $notBack->fresh()->status();
        };
        $makeActive = fn (): ?string => Livewire::test(ChangeStatus::class)->set('selected', [$old->id])->set('newSubstatus', 'Hired')->set('reason', 'Back at work')->call('reviewSelection')->get('rows')[0]['problem'];

        // Still abroad, they could be back at their old contractor
        $this->assertNull($makeActive());

        // Here on their new visa, and not handed over yet
        $worker->update(['entry_date' => today()]);
        $batch->update(['status' => 'arrived', 'arrived_at' => today()]);
        $this->assertSame("Came back as a new worker, now in VDR batch {$batch->batch_no}, so this old record stays inactive.", $makeActive());
        $this->assertSame('returned', $return());
        $this->assertSame(['inactive', LeaveApplication::AWAY_SUBSTATUS], [$old->fresh()->status, $old->fresh()->substatus]);

        // Handed over: at work on their new record
        $batch->fresh()->handOver(auth()->user(), today(), [$worker->id]);
        $contractor = $batch->workorder->contractor;
        $this->assertSame("Came back as a new worker, now at {$contractor->name}, so this old record stays inactive.", $makeActive());
        $notBack->update(['returned_at' => null]);
        $this->assertSame('returned', $return());
        $this->assertSame([$contractor->id], Worker::where('passport_no', 'N5555555')->where('status', 'active')->pluck('contractor_id')->all());

        // Another change to the old record is fine
        $this->assertNull($old->fresh()->substatusChangeProblem('Com/Deported'));
    }

    public function test_only_the_latest_record_of_someone_who_came_back_becomes_active_again(): void
    {
        $this->signIn();
        $away = ['status' => 'inactive', 'substatus' => LeaveApplication::AWAY_SUBSTATUS];
        $first = $this->worker('N5555555', $away);
        $neverBack = $this->leave($first, 90, -60);
        [$contract] = WorkerContract::startFor([$first], $first->contractor_id, today()->subMonths(5), 12, [], 'Aida');
        $return = fn (LeaveApplication $leave) => Livewire::test(LeaveApplications::class)->call('act', $leave->id, 'return')->call('markReturned')->assertHasNoErrors();
        $statuses = fn (Worker ...$workers): array => array_map(fn (Worker $worker) => $worker->fresh()->status, $workers);
        $problem = fn (Worker $worker): ?string => $worker->fresh()->substatusChangeProblem('Hired');

        // The contract kept for their return from leave ends as their new record begins
        $second = $this->comeBack('N5555555');
        $this->assertSame([today()->toDateString(), 'Came back as a new worker, by VDR batch '.VdrBatch::max('batch_no').'.'], [$contract->fresh()->ended_at->toDateString(), $contract->fresh()->end_reason]);

        // Away on leave from it too: the leave they never came back from is cleared up first
        $second->update($away);
        $onLeave = $this->leave($second, 5, 5);
        $return($neverBack);
        $this->assertSame(['inactive', 'inactive'], $statuses($first, $second));
        $return($onLeave);
        $this->assertSame(['inactive', 'active'], $statuses($first, $second));

        // On a new passport since, then run away
        Worker::replacing('Edit Worker', fn () => $second->fresh()->update(['passport_no' => 'N7777777']));
        $second->fresh()->changeSubstatus('Runaway', 'Left the site.', 'Aida');
        $this->assertSame("Came back as a new worker, now at {$second->contractor->name} (Runaway), so this old record stays inactive.", $problem($first));
        $this->assertNull($problem($second));

        // And back a third time, on that passport: neither old record is in use any more
        $third = $this->comeBack('N7777777');
        $this->assertSame(array_fill(0, 2, "Came back as a new worker, now at {$third->contractor->name}, so this old record stays inactive."), [$problem($first), $problem($second)]);
        $this->assertSame([$first->id, $second->id, $third->id], Worker::ofPerson($second->fresh())->orderBy('id')->pluck('id')->all());
    }

    public function test_a_mistake_in_who_came_back_is_put_right_and_their_old_record_linked(): void
    {
        Storage::fake();
        $this->signIn();
        $born = today()->subYears(30)->toDateString();
        $left = ['status' => 'inactive', 'substatus' => 'Com/Deported', 'date_of_birth' => $born];
        $correct = fn (Worker $worker, string $passportNo) => Livewire::test(EditWorker::class, ['worker' => $worker->fresh()])->set('form.passport_no', $passportNo)->call('submit');
        $replace = fn (Worker $worker, string $passportNo) => Livewire::test(EditWorker::class, ['worker' => $worker->fresh()])->call('addRow', 'new_passport')
            ->set('form.new_passport.0.passport_no', $passportNo)->set('form.new_passport.0.expires_at', today()->addYears(5)->toDateString())->call('submit');
        $upload = fn (Worker $worker, string $passportNo, string $as) => Livewire::test(UploadWorkerDocuments::class, ['worker' => $worker->fresh()])
            ->set('incoming', [UploadedFile::fake()->create('passport.pdf', 200, 'application/pdf')])->set('uploads.0.type', 'passport')->set('uploads.0.file_no', $passportNo)
            ->set('numberChoices.passport', $as)->set('newDetails.passport.expires_at', today()->addYears(5)->toDateString())->call('submit');

        $old = $this->worker('N5555555', $left);
        [$contract] = WorkerContract::startFor([$old], $old->contractor_id, today()->subMonths(5), 12, [], 'Aida');
        $now = $this->comeBack('N5555556');
        $this->assertNull($old->fresh()->came_back_as_id);

        // A mistake put right, not a new passport; and not while the old record is in use
        $replace($now, 'N5555555')->assertHasErrors(['form.new_passport.0.passport_no' => 'unique']);
        $old->update(['status' => 'active']);
        $correct($now, 'N5555555')->assertHasErrors(['form.passport_no' => 'unique']);
        $old->update(['status' => 'inactive']);
        $correct($now, 'N5555555')->assertHasNoErrors();
        $this->assertSame(['N5555555', $now->id, today()->toDateString()], [$now->fresh()->passport_no, $old->fresh()->came_back_as_id, $contract->fresh()->ended_at->toDateString()]);
        $this->assertSame(0, $now->pastPassports()->count());

        // As the passport is uploaded, the same
        $old = $this->worker('N6666666', $left);
        $now = $this->comeBack('N6666667');
        $upload($now, 'N6666666', 'new')->assertHasErrors('uploads.0.file_no');
        $upload($now, 'N6666666', 'correction')->assertHasNoErrors();
        $this->assertSame(['N6666666', $now->id], [$now->fresh()->passport_no, $old->fresh()->came_back_as_id]);

        // Two scans of it, only the first with the right no.: nothing would be corrected
        $old = $this->worker('N4444444', $left);
        $now = $this->comeBack('N4444445');
        $scans = [UploadedFile::fake()->create('front.pdf', 200, 'application/pdf'), UploadedFile::fake()->create('back.pdf', 200, 'application/pdf')];
        Livewire::test(UploadWorkerDocuments::class, ['worker' => $now->fresh()])->set('incoming', $scans)
            ->set('uploads.0.type', 'passport')->set('uploads.0.file_no', 'N4444444')->set('uploads.1.type', 'passport')->set('uploads.1.file_no', 'N4444445')
            ->call('submit')->assertHasErrors('uploads.0.file_no')
            ->set('uploads.1.file_no', 'N4444444')->set('numberChoices.passport', 'correction')->call('submit')->assertHasNoErrors();
        $this->assertSame(['N4444444', $now->id], [$now->fresh()->passport_no, $old->fresh()->came_back_as_id]);

        // Anyone else's stays refused: born another day, from another country, or not brought in by VDR
        $now = $this->comeBack('N7777778');
        foreach ([['date_of_birth' => '1980-05-05'], ['nationality' => 'Indonesia'], ['date_of_birth' => null]] as $i => $difference) {
            $other = $this->worker("N777777{$i}", $difference + $left);
            $correct($now, $other->passport_no)->assertHasErrors(['form.passport_no' => 'unique']);
            $upload($now, $other->passport_no, 'correction')->assertHasErrors('uploads.0.file_no');
        }
        $keyedIn = $this->worker('N8888889', ['date_of_birth' => $born, 'gender' => 'male', 'passport_expires_at' => today()->addYear()]);
        $correct($keyedIn, $this->worker('N8888888', $left)->passport_no)->assertHasErrors(['form.passport_no' => 'unique']);
    }

    /**
     * What is on the old record, what Edit Worker corrects on the new one (typed N5555556, Nepal, born thirty years ago)
     * or on the old one, and that they are linked. On 1 December 2026, its dates written out, as a provider runs before
     * the app's timezone is set.
     *
     * @return array<string, array{0: array<string, mixed>, 1: array<string, mixed>, 2?: string}>
     */
    public static function mistakesThatHidWhoCameBack(): array
    {
        $born = '1996-12-01';

        return [
            'the nationality' => [['passport_no' => 'N5555556', 'nationality' => 'Indonesia', 'date_of_birth' => $born], ['nationality' => 'Indonesia']],
            'the passport no. and nationality' => [['nationality' => 'Indonesia', 'date_of_birth' => $born], ['passport_no' => 'N5555555', 'nationality' => 'Indonesia']],
            'the passport no. and date of birth' => [['date_of_birth' => '1991-02-03'], ['passport_no' => 'N5555555', 'date_of_birth' => '1991-02-03']],
            'the passport no., and the same date of birth on both' => [['date_of_birth' => $born], ['passport_no' => 'N5555555', 'date_of_birth' => '1991-02-03']],
            'the nationality on the old record' => [['passport_no' => 'N5555556', 'nationality' => 'Indonesia', 'date_of_birth' => $born], ['nationality' => 'Nepal'], 'old'],
        ];
    }

    /**
     * @param  array<string, mixed>  $onOld
     * @param  array<string, mixed>  $corrected
     */
    #[DataProvider('mistakesThatHidWhoCameBack')]
    public function test_mistakes_put_right_in_one_save_link_the_old_record(array $onOld, array $corrected, string $record = 'new'): void
    {
        $this->travelTo('2026-12-01 10:00');
        $this->signIn();
        $old = $this->worker($onOld['passport_no'] ?? 'N5555555', ['status' => 'inactive', 'substatus' => 'Runaway', 'gender' => 'male', 'passport_expires_at' => today()->addYear(), ...$onOld]);
        $now = $this->comeBack('N5555556');
        $this->assertNull($old->fresh()->came_back_as_id);

        $page = Livewire::test(EditWorker::class, ['worker' => $record === 'old' ? $old->fresh() : $now->fresh()])->set('form.gender', 'male');
        foreach ($corrected as $field => $value) {
            $page->set("form.{$field}", $value);
        }
        $page->call('submit')->assertHasNoErrors();

        $this->assertSame([$now->id, null], [$old->fresh()->came_back_as_id, $now->fresh()->came_back_as_id]);
        $this->assertSame($old->fresh()->passport_no, $now->fresh()->passport_no);
        $this->assertNotNull($old->fresh()->substatusChangeProblem('Hired'));
    }

    public function test_a_worker_from_another_country_with_the_same_passport_no_is_another_person(): void
    {
        $this->signIn();
        $ram = $this->worker('C1234567', ['status' => 'inactive', 'substatus' => 'Runaway']);
        $batch = $this->batch('arrived', [$this->details()]);
        $batch->workers()->update(['cv_printed_at' => today()->subDays(3), 'entry_date' => today()->subDay()]);

        // Found and at work again while Budi, from Indonesia, waits to be handed over
        $this->assertNull($ram->substatusChangeProblem('Hired'));
        $ram->changeSubstatus('Hired', 'Back at work.', 'Aida');
        Livewire::test(BatchShow::class, ['batch' => $batch->fresh()])->call('startProgress', 'handover')->call('handOver')->assertHasNoErrors();
        $this->assertSame(['Budi Santoso', 'Ram Bahadur Rai'], Worker::where('passport_no', 'C1234567')->where('status', 'active')->orderBy('name')->pluck('name')->all());

        $ram->fresh()->changeSubstatus('Runaway', 'Left the site.', 'Aida');
        $this->assertNull($ram->fresh()->substatusChangeProblem('Hired'));
    }

    public function test_a_passport_no_typed_with_spaces_in_labour_is_still_recognised(): void
    {
        $this->signIn();
        $worker = $this->worker('N1111111', ['passport_expires_at' => today()->addYear()]);
        $edit = fn () => Livewire::test(EditWorker::class, ['worker' => $worker->fresh()]);

        // The passport they have, typed another way, is not a new one
        $edit()->call('addRow', 'new_passport')->set('form.new_passport.0.passport_no', 'n 1111111')->set('form.new_passport.0.expires_at', today()->addYears(5)->toDateString())
            ->call('submit')->assertHasErrors(['form.new_passport.0.passport_no' => 'not_in'])
            ->set('form.new_passport.0.passport_no', ' n 222 2222 ')->call('submit')->assertHasNoErrors();
        $this->assertSame(['N2222222', 'N1111111'], [$worker->fresh()->passport_no, $worker->fresh()->old_passport_no]);
        $edit()->set('form.passport_no', 'N 333 3333')->set('form.old_passport_no', 'n 111 1112')->call('submit')->assertHasNoErrors();
        $this->assertSame(['N3333333', 'N1111112'], [$worker->fresh()->passport_no, $worker->fresh()->old_passport_no]);

        $page = $this->fill($this->details(['passport_no' => 'N 3333333']))->call('submit')->assertHasErrors('form.passport_no');
        $this->assertStringContainsString('(active)', $page->errors()->first('form.passport_no'));
    }

    public function test_a_worker_active_again_on_their_old_record_is_not_handed_over(): void
    {
        $user = $this->signIn();
        $old = $this->worker('N6666666', ['status' => 'inactive', 'substatus' => 'Runaway']);
        $batch = $this->batch('arrived', [$this->details(['name' => 'Ram Bahadur Rai', 'passport_no' => 'N6666666'])], 'Nepal');
        $batch->workers()->update(['cv_printed_at' => today()->subDays(3), 'entry_date' => today()->subDay()]);
        $ids = $batch->workers()->pluck('id')->all();

        // Found and at work again, after they were applied for
        $old->update(['status' => 'active', 'substatus' => 'Hired']);
        $page = Livewire::test(BatchShow::class, ['batch' => $batch->fresh()])->call('startProgress', 'handover')->call('handOver')->assertHasErrors('progressIds');
        $this->assertSame("Ram Bahadur Rai can't be handed over yet: in Labour they are still at {$old->contractor->name} (active). Put that record right first, or untick them.", $page->errors()->first('progressIds'));
        $this->assertThrows(fn () => $batch->fresh()->handOver($user, today(), $ids), HttpException::class);
        $this->assertSame([1, 'arrived'], [Worker::where('passport_no', 'N6666666')->count(), $batch->fresh()->status]);

        $old->update(['status' => 'inactive', 'substatus' => 'Com/Deported']);
        $page->call('handOver')->assertHasNoErrors();
        $this->assertSame('handed_over', $batch->fresh()->status);
    }

    public function test_a_passport_no_someone_took_first_is_refused_as_the_worker_is_saved(): void
    {
        $user = $this->signIn();
        $batch = $this->batch(workers: [$this->details(), $this->details(['name' => 'Agus Wijaya', 'passport_no' => 'C7654321'])]);
        $agus = $batch->workers()->firstWhere('name', 'Agus Wijaya');
        $refused = "Budi Santoso has this passport no. already, in batch {$batch->batch_no}.";

        // Past the form's own check, as someone else saves first
        $this->assertSame([$refused], $this->batch()->addWorkers($user, [VdrBiodata::cleaned($this->details(['name' => 'Budi S']))]));
        $this->assertSame($refused, $batch->changeWorker($user, $agus, VdrBiodata::cleaned($this->details(['name' => 'Agus Wijaya']))));
        $this->assertSame(['C1234567', 'C7654321'], VdrBatchWorker::orderBy('passport_no')->pluck('passport_no')->all());
    }

    public function test_a_workers_details_change_until_the_batch_is_received(): void
    {
        $this->signIn();
        $batch = $this->batch(workers: [$this->details()]);
        $worker = $batch->workers()->sole();
        $edit = route('vdr.batches.edit-worker', [$batch, $worker]);
        Livewire::test(BatchShow::class, ['batch' => $batch])->assertSee($edit);

        $this->fill(['passport_no' => 'C9999999', 'salary' => '1800', 'nationality' => 'Nepal'], $batch, $worker)->assertSet('form.name', 'Budi Santoso')
            ->call('submit')->assertHasNoErrors()->assertRedirect(route('vdr.batches.show', $batch));
        $this->assertSame(['C9999999', '1800.00', 'Indonesia'], [$worker->fresh()->passport_no, $worker->fresh()->salary, $worker->fresh()->nationality]);
        $this->assertSame('Details of Budi Santoso (C1234567) changed: now Budi Santoso (C9999999).', $batch->logs()->first()->remarks);

        // Of another batch
        $this->get(route('vdr.batches.edit-worker', [$this->batch(), $worker]))->assertNotFound();

        // Received while the form is open: nothing is saved
        $page = $this->fill(['name' => 'Someone Else'], $batch, $worker);
        $batch->update(['status' => 'received']);
        $page->call('submit')->assertHasErrors('form')->assertSee('no longer a draft');
        $this->assertSame('Budi Santoso', $worker->fresh()->name);
        $this->get($edit)->assertRedirect(route('vdr.batches.show', $batch));
    }

    public function test_view_only_staff_neither_add_nor_change_workers(): void
    {
        $this->signIn(['view_only_modules' => ['vdr']]);
        $batch = $this->batch(workers: [$this->details()]);
        $urls = [route('vdr.batches.add-worker', $batch), route('vdr.batches.upload-workers', $batch), route('vdr.batches.edit-worker', [$batch, $batch->workers()->sole()])];

        $this->get(route('vdr.batches.show', $batch))->assertOk()->assertSee('Budi Santoso')->assertDontSee($urls);
        foreach ($urls as $url) {
            $this->get($url)->assertForbidden();
        }
    }

    public function test_an_uploaded_file_is_reviewed_row_by_row_and_the_good_rows_added(): void
    {
        $this->signIn();
        $recruiter = Recruiter::named('PT Cahaya', 'Indonesia');
        Recruiter::named('PT Lama', 'Indonesia')->update(['is_active' => false]);
        $other = $this->batch(workers: [$this->details(['passport_no' => 'C0000001'])]);
        $this->worker('N2222222', ['status' => 'inactive', 'substatus' => 'Runaway']);
        $expiry = today()->addYears(3);
        $serial = (int) now()->setDate(1899, 12, 30)->startOfDay()->diffInDays($expiry);
        $batch = $this->batch();

        $page = Livewire::test(UploadWorkers::class, ['batch' => $batch])->set('file', $this->file([
            $this->row('Budi Santoso', 'c 1111111', ['expiry' => $serial, 'biodata' => 'Own', 'recruiter' => '']),
            $this->row('Agus Wijaya', 'N2222222', ['trade' => 'General Worker', 'born' => '1995-08-05', 'country' => '']),
            '',
            $this->row('Twice', 'C1111111'),
            $this->row('Taken', 'C0000001'),
            $this->row('No Such Recruiter', 'C3333333', ['recruiter' => 'Unknown Agency']),
            $this->row('No Recruiter', 'C4444444', ['recruiter' => '']),
            $this->row('Another Country', 'C5555555', ['country' => 'Nepal']),
            $this->row('Bad Date', 'C6666666', ['born' => '31/02/1995']),
            $this->row('Only A Year', 'C7777777', ['born' => '1995']),
            $this->row('Hidden Recruiter', 'C8888888', ['recruiter' => 'PT Lama']),
        ]))->call('review')->assertHasNoErrors()
            ->assertSee('Add 2 workers')->assertSee('Was in Labour before: Ram Bahadur Rai')->assertSee('Configuration &gt; Labour &gt; Recruiters', false)
            ->assertSeeInOrder(['Budi Santoso', $expiry->format('d M Y'), '05 Aug 1995'])->assertSee('31/02/1995');
        $problems = collect($page->get('rows'))->pluck('problem', 'line');
        $this->assertSame([2, 3, 5, 6, 7, 8, 9, 10, 11, 12], $problems->keys()->all());
        $this->assertNull($problems[2]);
        $this->assertNull($problems[3]);
        foreach ([5 => 'only the first row', 6 => "already, in batch {$other->batch_no}.", 7 => 'not on the list of recruiters', 8 => 'need their recruiter', 9 => 'The batch is for workers from Indonesia, not Nepal.', 10 => 'must be a date', 11 => 'must be a date', 12 => 'is hidden on the list of recruiters. Ask a Super Admin to show it again'] as $line => $says) {
            $this->assertStringContainsString($says, $problems[$line]);
        }
        $this->assertSame(0, $batch->workers()->count());

        // Someone else applies for one of them before it is confirmed
        $this->batch(workers: [$this->details(['passport_no' => 'N2222222', 'name' => 'Agus W'])]);
        $page->call('apply')->assertSee('1 worker added')->assertSee('Agus W has this passport no. already');

        $added = $batch->workers()->sole();
        $this->assertSame(['own', 'C1111111', null, $expiry->toDateString(), '1995-08-05', 'M', 'Indonesia', 'GW', '1700.00'],
            [$added->biodata_type, $added->passport_no, $added->recruiter_id, $added->passport_expires_at->toDateString(), $added->date_of_birth->toDateString(), $added->gender, $added->nationality, $added->trade, $added->salary]);
        $this->assertSame('Added 1 worker from workers.csv: Budi Santoso.', $batch->logs()->first()->remarks);
        $page->call('apply')->assertStatus(400);
        $this->assertSame($recruiter->id, $other->workers()->sole()->recruiter_id);
    }

    public function test_an_uploaded_file_adds_no_more_workers_than_the_quota_has_places_left(): void
    {
        $this->signIn();
        $batch = $this->batch(workers: [$this->details()]);
        $batch->workorder->quota->update(['approved_count' => 3]);

        $page = Livewire::test(UploadWorkers::class, ['batch' => $batch])
            ->set('file', $this->file([$this->row('Agus', 'C1111111'), $this->row('Dedi', 'C2222222'), $this->row('Eko', 'C3333333')]))->call('review');
        $this->assertSame([null, null, 'No place left for them in the quota: it has 2 places left.'], array_column($page->get('rows'), 'problem'));

        // One of the two places goes before it is confirmed
        $this->fill($this->details(['name' => 'Fajar', 'passport_no' => 'C4444444']), $batch->fresh())->call('submit')->assertHasNoErrors();
        $page->call('apply')->assertSee('The quota is used up: all 3 approved workers have been applied for.');
        $this->assertSame(['Agus', 'Budi Santoso', 'Fajar'], $batch->workers()->reorder('name')->pluck('name')->all());
    }

    public function test_the_template_can_be_uploaded_as_it_is_and_a_file_without_its_headings_cannot(): void
    {
        $this->signIn();
        $upload = fn (string $type, string $contents) => Livewire::test(UploadWorkers::class, ['batch' => $this->batch(type: $type)])->set('file', UploadedFile::fake()->createWithContent('t.csv', $contents))->call('review');

        foreach (['normal' => 'OWN BIO', 'outsource' => 'OWN BIO – Outsource'] as $type => $biodata) {
            $template = Livewire::test(UploadWorkers::class, ['batch' => $this->batch(type: $type)])->call('downloadTemplate')->assertFileDownloaded('vdr-workers-template.csv');
            $upload($type, base64_decode($template->effects['download']['content']))->assertHasNoErrors()->assertSee('Add 1 worker')->assertSee($biodata);
        }

        $headings = "Name,Passport no.,Passport expiry,Gender,Date of birth,Place of birth,Biodata,Trade\nBudi,C1234567";
        $upload('normal', $headings)->assertHasErrors('file')->assertSee('Missing: Passport place of issue, Salary.');
        $upload('outsource', $headings)->assertHasNoErrors();
    }

    public function test_a_file_may_say_the_biodata_type_as_legacy_or_the_proposal_does(): void
    {
        $this->signIn();
        Recruiter::named('PT Cahaya', 'Indonesia');
        $types = fn (string $type): array => array_map(fn (array $row): array => [$row['details']['biodata_type'], $row['problem']], Livewire::test(UploadWorkers::class, ['batch' => $this->batch(type: $type)])->set('file', $this->file(array_map(
            fn (string $biodata, int $i): string => $this->row("Worker {$i}", "C100000{$i}", ['biodata' => $biodata]), $cells = ['CLAB BIO (IV)', 'Own Bio', 'Clab', 'Clab IV', 'OWN BIO - Outsource', 'Any'], array_keys($cells))))->call('review')->get('rows'));

        $not = 'Under this workorder the biodata type is CLAB BIO, CLAB BIO (IV) or OWN BIO.';
        $this->assertSame([['clab_iv', null], ['own', null], ['clab', null], ['clab_iv', null], ['own_outsource', $not], ['Any', $not]], $types('normal'));
        $this->assertSame(['clab_iv_outsource', 'own_outsource', 'clab_outsource', 'clab_iv_outsource', 'own_outsource', 'Any'], array_column($types('outsource'), 0));
    }

    public function test_the_biodata_kept_in_candidates_moves_onto_the_workers_and_back(): void
    {
        $this->signIn();
        $migration = include database_path('migrations/2026_12_29_215257_move_biodata_onto_vdr_batch_workers.php');
        $normal = $this->batch(workers: [$this->details()]);
        $outsource = $this->batch('handed_over', [$this->details(['name' => 'Agus Wijaya', 'passport_no' => 'C7654321', 'biodata_type' => 'own_outsource'])], type: 'outsource');
        $agus = $this->worker('C7654321', ['name' => 'Agus Wijaya', 'type' => 'outsource', 'biodata_type' => 'own_outsource']);
        $outsource->workers()->sole()->update(['worker_id' => $agus->id]);
        $keyedIn = $this->worker('N1111111', ['type' => 'normal', 'biodata_type' => 'clab']);
        $before = fn (): array => VdrBatchWorker::orderBy('id')->get()->map(fn (VdrBatchWorker $worker) => $worker->only(array_keys(VdrBiodata::LABELS)))->all();
        $details = $before();

        // Back: each has a candidate's biodata of their own, of the three types there were
        $migration->down();
        $this->assertSame([['own', 'Agus Wijaya', 'Surabaya'], ['clab', 'Budi Santoso', 'Surabaya']], DB::table('vdr_biodata')->orderBy('name')->get()->map(fn (object $biodata) => [$biodata->type, $biodata->name, $biodata->place_of_birth])->all());
        $this->assertSame(DB::table('vdr_biodata')->orderBy('id')->pluck('id')->all(), DB::table('vdr_batch_workers')->orderBy('id')->pluck('vdr_biodata_id')->all());
        $this->assertSame(['own', 'own', 'clab'], [DB::table('vdr_batch_workers')->where('name', 'Agus Wijaya')->value('biodata_type'), $agus->fresh()->biodata_type, $keyedIn->fresh()->biodata_type]);
        DB::table('vdr_biodata')->insert(['reference_no' => 'BIO-26-10001', 'type' => 'clab', 'name' => 'Never Applied For', 'passport_no' => 'C0000009', 'nationality' => 'Nepal', 'received_at' => '2026-12-01']);

        // And forward again: on the workers, with the one never applied for kept in the old table
        $migration->up();
        $this->assertEquals($details, $before());
        $this->assertSame([['Never Applied For'], false, ['own_outsource', 'clab']],
            [DB::table('old_vdr_biodata')->whereNull('vdr_batch_worker_id')->pluck('name')->all(), Schema::hasColumn('vdr_batch_workers', 'vdr_biodata_id'), [$agus->fresh()->biodata_type, $keyedIn->fresh()->biodata_type]]);
        $this->assertSame('clab', $normal->workers()->sole()->biodata_type);
    }
}
