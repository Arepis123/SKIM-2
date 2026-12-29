<?php

namespace Tests\Feature;

use App\Livewire\Labour\ChangeStatus;
use App\Livewire\Labour\EditWorker;
use App\Livewire\Labour\LeaveApplications;
use App\Livewire\Labour\UploadWorkerDocuments;
use App\Livewire\Vdr\Batches\Create as BatchCreate;
use App\Livewire\Vdr\Batches\Show as BatchShow;
use App\Livewire\Vdr\Candidates\Form;
use App\Livewire\Vdr\Candidates\Import;
use App\Livewire\Vdr\Candidates\Index;
use App\Models\ActivityLog;
use App\Models\Contractor;
use App\Models\LeaveApplication;
use App\Models\PermitRenewal;
use App\Models\Recruiter;
use App\Models\User;
use App\Models\VdrBatch;
use App\Models\VdrBiodata;
use App\Models\VdrWorkorder;
use App\Models\Worker;
use App\Models\WorkerContract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** VDR > Candidates: added one by one or uploaded, changed until their batch is received, and picked for a batch. */
class VdrCandidatesTest extends TestCase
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

    /** @return array<string, mixed> a candidate's details, enough to be added */
    private function details(array $changes = []): array
    {
        return [
            'name' => 'Budi Santoso', 'passport_no' => 'C1234567', 'passport_expires_at' => today()->addYears(4)->toDateString(), 'gender' => 'M',
            'date_of_birth' => today()->subYears(30)->toDateString(), 'nationality' => 'Indonesia', 'type' => 'clab', 'trade' => 'GW', ...$changes,
        ];
    }

    private function candidate(array $changes = []): VdrBiodata
    {
        return VdrBiodata::register(VdrBiodata::cleaned($this->details($changes)));
    }

    private function workorder(Contractor $contractor): VdrWorkorder
    {
        $workorder = VdrWorkorder::create([
            'contractor_id' => $contractor->id, 'worker_type' => 'normal', 'workorder_no' => VdrWorkorder::nextWorkorderNo(today()),
            'submitted_at' => today()->subMonth(), 'created_by' => 'Aida',
        ]);
        $workorder->quota()->create(['approval_no' => 'KSM/1', 'approved_count' => 10, 'approved_at' => today()->subMonth(), 'expires_at' => today()->addMonths(11)]);

        return $workorder;
    }

    /** $candidate in a batch at $status, under a new workorder. */
    private function batch(VdrBiodata $candidate, string $status = 'draft'): VdrBatch
    {
        $batch = $this->workorder($this->contractor())->batches()->create([
            'batch_no' => VdrBatch::nextBatchNo(), 'status' => $status, 'country' => 'Indonesia', 'branch' => 'KL',
            'submitted_at' => today(), 'sender_name' => 'Izzat', 'sender_phone' => '+60123456789',
        ]);
        $batch->addWorkers([$candidate]);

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
        $batch = $this->batch($this->candidate(['name' => 'Ram Bahadur Rai', 'passport_no' => $passportNo, 'nationality' => 'Nepal']), 'arrived');
        $batch->workers()->update(['cv_printed_at' => today()->subWeek(), 'entry_date' => today()->subDay()]);
        $batch->fresh()->handOver(auth()->user(), today(), $batch->workers()->pluck('id')->all());

        return $batch->workers()->sole()->labourWorker;
    }

    private function fill(VdrBiodata|array $for, array $changes = [])
    {
        $page = $for instanceof VdrBiodata ? Livewire::test(Form::class, ['candidate' => $for]) : Livewire::test(Form::class);
        foreach ($for instanceof VdrBiodata ? $changes : $for as $column => $value) {
            $page->set("form.{$column}", $value);
        }

        return $page;
    }

    public function test_a_candidate_is_added_and_can_be_put_in_a_batch(): void
    {
        $this->signIn();
        $contractor = $this->contractor();

        $this->fill($this->details(['name' => ' Budi  Santoso ', 'passport_no' => ' c 1234567 ', 'type' => 'own', 'contractor_id' => (string) $contractor->id]))
            ->call('submit')->assertHasNoErrors()->assertRedirect(route('vdr.candidates.index'));

        $candidate = VdrBiodata::sole();
        $this->assertSame(['Budi Santoso', 'C1234567', $contractor->id, null, 'BIO-'.today()->format('y').'-10001', today()->toDateString()],
            [$candidate->name, $candidate->passport_no, $candidate->contractor_id, $candidate->recruiter_id, $candidate->reference_no, $candidate->received_at->toDateString()]);
        $this->assertSame('BIO-'.today()->format('y').'-10002', $this->candidate(['name' => 'Agus Wijaya', 'passport_no' => 'C7654321'])->reference_no);

        // Of no recruiter, and still picked for a batch
        $workorder = $this->workorder($contractor);
        Livewire::test(BatchCreate::class, ['workorder' => $workorder])->set('country', 'Indonesia')->assertSee('Budi Santoso')
            ->set('biodataIds', [(string) $candidate->id])->call('submit')->assertHasNoErrors();
        $worker = $workorder->batches()->sole()->workers()->sole();
        $this->assertSame([$candidate->id, 'C1234567', null], [$worker->vdr_biodata_id, $worker->passport_no, $worker->recruiter_id]);

        Livewire::test(Index::class)->assertSee('Budi Santoso')->assertSee((string) $worker->batch->batch_no)
            ->set('state', 'available')->assertDontSee('Budi Santoso')->assertSee('C7654321');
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
            'OWN without its contractor' => [['type' => 'own'], 'contractor_id'],
            'under 18' => [['date_of_birth' => '2008-12-02'], 'date_of_birth'],
            'an expired passport' => [['passport_expires_at' => '2026-12-01'], 'passport_expires_at'],
            'another country' => [['nationality' => 'Japan'], 'nationality'],
            'a trade not on the list' => [['trade' => 'ZZ'], 'trade'],
            'no trade' => [['trade' => ''], 'trade'],
            'received tomorrow' => [['received_at' => '2026-12-02'], 'received_at'],
        ];
    }

    #[DataProvider('wrongDetails')]
    public function test_details_a_candidate_cannot_have(array $wrong, string $column): void
    {
        $this->travelTo('2026-12-01 10:00');
        $this->signIn();

        $this->fill($this->details($wrong))->call('submit')->assertHasErrors("form.{$column}");
        $this->assertSame(0, VdrBiodata::count());
    }

    public function test_a_passport_no_is_one_persons(): void
    {
        $this->signIn();
        $batch = $this->batch($this->candidate());
        $this->worker('N1111111');
        $this->worker('N2222222', ['status' => 'inactive', 'substatus' => 'Runaway']);

        $page = $this->fill($this->details(['name' => 'Agus Wijaya', 'passport_no' => 'c1234567']))->call('submit')->assertHasErrors('form.passport_no');
        $this->assertStringContainsString("in batch {$batch->batch_no}", $page->errors()->first('form.passport_no'));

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
        $this->assertSame(0, VdrBiodata::count());

        // Not back from leave by its return date, or not renewed: coming back through VDR is one way left
        $this->travel(1)->days();
        $renewal->workers()->update(['outcome' => 'not_renewed']);
        foreach (['N3333333', 'N4444444'] as $passportNo) {
            $this->fill($this->details(['passport_no' => $passportNo]))->assertSee('was in Labour before')->call('submit')->assertHasNoErrors();
        }

        // Someone who will not come back from their leave has left already
        $leave->update(['return_by' => today()->addDays(9)]);
        VdrBiodata::query()->delete();
        $away->update(['substatus' => 'Runaway']);
        $this->fill($this->details(['passport_no' => 'N3333333']))->call('submit')->assertHasNoErrors();
    }

    public function test_a_worker_skim_brought_in_can_be_a_candidate_again_once_they_have_left(): void
    {
        $this->signIn();
        $first = $this->candidate();
        $batch = $this->batch($first, 'completed');
        $labour = $this->worker('C1234567', ['name' => 'Budi Santoso', 'status' => 'active']);
        $came = $batch->workers()->sole();
        $came->update(['entry_date' => today()->subYear(), 'handed_over_at' => today()->subYear(), 'worker_id' => $labour->id]);
        $again = fn () => $this->fill($this->details())->call('submit');

        // Not while they are active in Labour, even on another passport by now
        $again()->assertHasErrors('form.passport_no');
        $labour->update(['passport_no' => 'C8888888']);
        $again()->assertHasErrors('form.passport_no');

        $labour->update(['passport_no' => 'C1234567', 'status' => 'inactive', 'substatus' => 'Com/Deported']);
        $again()->assertHasNoErrors();
        $second = VdrBiodata::whereKeyNot($first->id)->sole();
        $this->assertTrue(VdrBiodata::availableFor($this->workorder($this->contractor()), 'Indonesia')->whereKey($second->id)->exists());

        // Once is enough: they are a candidate now
        $this->assertStringContainsString('is not in a batch yet', $again()->assertHasErrors('form.passport_no')->errors()->first('form.passport_no'));

        // Someone who did not turn up stays with the batch they were applied for in
        $second->delete();
        $came->update(['is_ptm' => true, 'entry_date' => null, 'handed_over_at' => null, 'worker_id' => null]);
        $again()->assertHasErrors('form.passport_no');
    }

    public function test_the_old_record_of_someone_who_came_back_stays_inactive(): void
    {
        $this->signIn();
        $old = $this->worker('N5555555', ['status' => 'inactive', 'substatus' => LeaveApplication::AWAY_SUBSTATUS, 'permit_expires_at' => today()->subMonth()]);
        $notBack = $this->leave($old, 90, -60);
        $batch = $this->batch($this->candidate(['name' => 'Ram Bahadur Rai', 'passport_no' => 'N5555555', 'nationality' => 'Nepal']), 'visa_approved');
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
        $batch = $this->batch($this->candidate(), 'arrived');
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
        $batch = $this->batch($this->candidate(['name' => 'Ram Bahadur Rai', 'passport_no' => 'N6666666', 'nationality' => 'Nepal']), 'arrived');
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

    public function test_a_passport_no_someone_took_first_is_refused_as_the_candidate_is_saved(): void
    {
        $user = $this->signIn();
        $this->candidate();
        $other = $this->candidate(['name' => 'Agus Wijaya', 'passport_no' => 'C7654321']);

        $this->assertThrows(fn () => $this->candidate(['name' => 'Budi S']), ValidationException::class, 'Budi Santoso (BIO-');
        $this->assertStringContainsString('has this passport no. already', $other->changeDetails(VdrBiodata::cleaned($this->details(['name' => 'Agus Wijaya'])), $user));
        $this->assertSame(['C1234567', 'C7654321'], VdrBiodata::orderBy('passport_no')->pluck('passport_no')->all());
    }

    public function test_changes_follow_into_a_draft_batch_and_stop_once_it_is_received(): void
    {
        $this->signIn();
        $candidate = $this->candidate();
        $batch = $this->batch($candidate);
        $recruiter = Recruiter::named('PT Cahaya', 'Indonesia');

        // The batch is for one country, and open to its contractor: those stay, whatever is sent
        $this->fill($candidate, ['passport_no' => 'C9999999', 'recruiter_id' => (string) $recruiter->id, 'nationality' => 'Nepal', 'salary' => '1800'])
            ->call('submit')->assertHasNoErrors();
        $candidate->refresh();
        $worker = $batch->workers()->sole();
        $this->assertSame(['C9999999', 'Indonesia', '1800.00'], [$candidate->passport_no, $candidate->nationality, $candidate->salary]);
        $this->assertSame(['C9999999', $recruiter->id], [$worker->passport_no, $worker->recruiter_id]);
        $this->assertTrue($batch->logs()->where('remarks', 'like', '%now Budi Santoso (C9999999)%')->exists());

        // Received while the form is open: nothing is saved
        $page = $this->fill($candidate, ['name' => 'Someone Else']);
        $batch->update(['status' => 'received']);
        $page->call('submit')->assertHasErrors('form')->assertSee('no longer a draft');
        $this->assertSame(['Budi Santoso', 'Budi Santoso'], [$candidate->fresh()->name, $worker->fresh()->name]);
        $this->get(route('vdr.candidates.edit', $candidate))->assertForbidden();
    }

    public function test_only_a_candidate_in_no_batch_is_deleted(): void
    {
        $this->signIn();
        $free = $this->candidate();
        $page = Livewire::test(Index::class)->call('startDelete', $free->id)->assertSee('Delete Budi Santoso?');

        // Put in a batch by someone else meanwhile
        $batch = $this->batch($free);
        $page->call('delete');
        $this->assertModelExists($free);
        $page->call('startDelete', $free->id)->assertStatus(400);

        $batch->workers()->sole()->delete();
        Livewire::test(Index::class)->call('startDelete', $free->id)->call('delete');
        $this->assertModelMissing($free);
    }

    public function test_whoever_can_no_longer_be_applied_for_is_taken_off_the_selection(): void
    {
        $this->signIn();
        [$budi, $agus, $citra] = array_map(fn (string $name, string $passport) => $this->candidate(['name' => $name, 'passport_no' => $passport]),
            ['Budi Santoso', 'Agus Wijaya', 'Citra Dewi'], ['C1111111', 'C2222222', 'C3333333']);
        $workorder = $this->workorder($this->contractor());
        $page = Livewire::test(BatchCreate::class, ['workorder' => $workorder])->set('country', 'Indonesia')
            ->set('biodataIds', array_map(fn (VdrBiodata $candidate) => (string) $candidate->id, [$budi, $agus, $citra]));

        // Back from the Candidates page, where one was changed and another deleted
        $agus->update(['nationality' => 'Nepal']);
        $citra->delete();
        $page->call('refreshCandidates')->assertSet('biodataIds', [(string) $budi->id])
            ->assertSee('Taken off the selection, as they can no longer be applied for here: Agus Wijaya and 1 deleted from Candidates.');
        $page->set('biodataIds', [(string) $budi->id])->assertHasNoErrors();

        // Someone else applies for the last one: nothing is registered
        $this->batch($budi);
        $page->call('submit')->assertHasErrors('biodataIds')->assertSet('biodataIds', [])->assertSee('Budi Santoso');
        $this->assertSame(0, $workorder->batches()->count());
    }

    public function test_view_only_staff_see_the_list_and_change_nothing(): void
    {
        $this->signIn(['view_only_modules' => ['vdr']]);
        $candidate = $this->candidate();

        $this->get(route('vdr.candidates.index'))->assertOk()->assertSee('Budi Santoso')
            ->assertDontSee(route('vdr.candidates.create'))->assertDontSee(route('vdr.candidates.edit', $candidate));
        Livewire::test(Index::class)->set('search', 'budi')->assertSee('C1234567');
        Livewire::test(Index::class)->call('startDelete', $candidate->id)->assertForbidden();
        foreach ([route('vdr.candidates.create'), route('vdr.candidates.upload'), route('vdr.candidates.edit', $candidate)] as $url) {
            $this->get($url)->assertForbidden();
        }
    }

    public function test_an_uploaded_file_is_reviewed_row_by_row_and_the_good_rows_added(): void
    {
        $this->signIn();
        $contractor = $this->contractor();
        $recruiter = Recruiter::named('PT Cahaya', 'Indonesia');
        Recruiter::named('PT Lama', 'Indonesia')->update(['is_active' => false]);
        $this->candidate(['passport_no' => 'C0000001']);
        $this->worker('N2222222', ['status' => 'inactive', 'substatus' => 'Runaway']);
        $expiry = today()->addYears(3);
        $serial = (int) now()->setDate(1899, 12, 30)->startOfDay()->diffInDays($expiry);
        $good = fn (string $name, string $passport, array $changes = []) => implode(',', [...[
            'name' => $name, 'passport' => $passport, 'expiry' => $expiry->format('d/m/Y'), 'gender' => 'male', 'born' => '5/8/1995',
            'country' => 'INDONESIA', 'biodata' => 'clab', 'clab_id' => '', 'trade' => 'gw', 'recruiter' => '',
        ], ...$changes]);
        $file = UploadedFile::fake()->createWithContent('candidates.csv', implode("\n", [
            'Name,PASSPORT NO,Passport Expiry,Sex,DOB,Country,Biodata,CLAB ID,Trade,Recruiter',
            $good('Budi Santoso', 'c 1111111', ['expiry' => $serial, 'biodata' => 'Own', 'clab_id' => strtolower($contractor->clab_id), 'recruiter' => 'pt cahaya']),
            $good('Agus Wijaya', 'N2222222', ['trade' => 'General Worker', 'born' => '1995-08-05']),
            '',
            $good('Twice', 'C1111111'),
            $good('Taken', 'C0000001'),
            $good('No Such Recruiter', 'C3333333', ['recruiter' => 'Unknown Agency']),
            $good('No Such Contractor', 'C4444444', ['biodata' => 'OWN', 'clab_id' => 'CLAB999999']),
            $good('Own Of None', 'C5555555', ['biodata' => 'OWN']),
            $good('Bad Date', 'C6666666', ['born' => '31/02/1995']),
            $good('Only A Year', 'C7777777', ['born' => '1995']),
            $good('Hidden Recruiter', 'C8888888', ['recruiter' => 'PT Lama']),
        ]));

        $page = Livewire::test(Import::class)->set('file', $file)->call('review')->assertHasNoErrors()
            ->assertSee('Add 2 candidates')->assertSee('Was in Labour before: Ram Bahadur Rai')->assertSee('Configuration &gt; Labour &gt; Recruiters', false)
            ->assertSeeInOrder(['Budi Santoso', $expiry->format('d M Y'), '05 Aug 1995'])->assertSee('31/02/1995');
        $problems = collect($page->get('rows'))->pluck('problem', 'line');
        $this->assertSame([2, 3, 5, 6, 7, 8, 9, 10, 11, 12], $problems->keys()->all());
        $this->assertNull($problems[2]);
        $this->assertNull($problems[3]);
        foreach ([5 => 'only the first row', 6 => 'has this passport no. already', 7 => 'not on the list of recruiters', 8 => 'No contractor has the CLAB ID', 9 => 'needs its contractor', 10 => 'must be a date', 11 => 'must be a date', 12 => 'is hidden on the list of recruiters. Leave it blank, or ask a Super Admin to show it again'] as $line => $says) {
            $this->assertStringContainsString($says, $problems[$line]);
        }
        $this->assertSame(1, VdrBiodata::count());

        // Someone else adds one of them before it is confirmed
        $this->candidate(['passport_no' => 'N2222222', 'name' => 'Agus W']);
        $page->call('apply')->assertSee('1 candidate added')->assertSee('Agus W (');

        $added = VdrBiodata::where('passport_no', 'C1111111')->sole();
        $this->assertSame(['own', $contractor->id, $recruiter->id, $expiry->toDateString(), '1995-08-05', 'M', 'Indonesia', 'GW'],
            [$added->type, $added->contractor_id, $added->recruiter_id, $added->passport_expires_at->toDateString(), $added->date_of_birth->toDateString(), $added->gender, $added->nationality, $added->trade]);
        $this->assertSame(3, VdrBiodata::count());
        $this->assertTrue(ActivityLog::where('module', 'vdr')->where('description', '1 candidate uploaded from candidates.csv')->exists());
        $page->call('apply')->assertStatus(400);
    }

    public function test_the_template_can_be_uploaded_as_it_is_and_a_file_without_its_headings_cannot(): void
    {
        $this->signIn();
        $this->contractor(['clab_id' => 'CLAB001234']);
        $template = Livewire::test(Import::class)->call('downloadTemplate')->assertFileDownloaded('candidates-template.csv');

        Livewire::test(Import::class)->set('file', UploadedFile::fake()->createWithContent('t.csv', base64_decode($template->effects['download']['content'])))
            ->call('review')->assertHasNoErrors()->assertSee('Add 1 candidate');

        Livewire::test(Import::class)->set('file', UploadedFile::fake()->createWithContent('t.csv', "Name,Passport no.\nBudi,C1234567"))
            ->call('review')->assertHasErrors('file')->assertSee('Missing: Passport expiry, Gender');
    }
}
