<?php

namespace Tests\Feature;

use App\Livewire\LocalTransfers\Create;
use App\Livewire\Notifications\Index as Notifications;
use App\Models\ActivityLog;
use App\Models\ApprovalRequest;
use App\Models\Contractor;
use App\Models\DoneMark;
use App\Models\LocalTransfer;
use App\Models\User;
use App\Models\Worker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class StoredNamesTest extends TestCase
{
    use RefreshDatabase;

    private function contractor(string $name): Contractor
    {
        static $n = 0;
        $n++;

        return Contractor::create([
            'clab_id' => sprintf('CLAB%06d', $n), 'registration_no' => "R{$n}", 'name' => $name, 'ssm_no' => "S{$n}",
            'cidb_grade' => 'G5', 'cidb_expires_at' => today()->addYear(), 'state' => 'Selangor', 'hq_city' => 'Shah Alam',
            'pic_name' => 'PIC', 'phone' => '012', 'workers' => 0, 'status' => 'active',
            'membership_status' => 'active', 'membership_expires_at' => today()->addYear(), 'registered_at' => '2026-01-01',
        ]);
    }

    private function worker(Contractor $contractor, string $name): Worker
    {
        static $n = 0;
        $n++;

        $worker = $contractor->workerRecords()->create([
            'name' => $name, 'passport_no' => sprintf('T%07d', $n), 'nationality' => 'Nepal',
            'permit_expires_at' => today()->addYear(), 'passport_expires_at' => today()->addYears(3), 'entered_at' => today()->subYears(2),
        ])->fresh();
        $worker->employments()->create(['contractor_id' => $contractor->id, 'started_at' => today()->subYears(2)]);

        return $worker;
    }

    /** Aida asks for a transfer of one of Bina Jaya's workers to Mega Bina, from the worker. */
    private function requestTransfer(User $staff, string $worker): LocalTransfer
    {
        $bina = Contractor::firstWhere('name', 'Bina Jaya Sdn. Bhd.') ?? $this->contractor('Bina Jaya Sdn. Bhd.');
        $mega = Contractor::firstWhere('name', 'Mega Bina Sdn. Bhd.') ?? $this->contractor('Mega Bina Sdn. Bhd.');

        Livewire::actingAs($staff)->withQueryParams(['worker' => $this->worker($bina, $worker)->id])->test(Create::class)
            ->set('toId', (string) $mega->id)->set('reason', 'Workers needed at the new site.')
            ->call('submit')->assertHasNoErrors();

        return LocalTransfer::latest('id')->first();
    }

    public function test_a_transfer_keeps_the_names_of_who_asked_verified_and_approved_it_after_they_are_renamed(): void
    {
        $staff = User::factory()->create(['name' => 'Aida', 'role' => User::ROLE_STAFF]);
        $hou = $this->nameApprover('local_transfer', User::factory()->create(['name' => 'Lim Siew Peng']), 'hou_verified');
        $ceo = User::factory()->ceo()->create(['name' => 'Datuk Hamid']);
        $transfer = $this->requestTransfer($staff, 'Ram Bahadur Rai');
        $transfer->approvalRequest->approve($hou, 'Quota checked.');
        Livewire::actingAs($ceo)->test(Notifications::class)->call('showRequest', $transfer->fresh()->approvalRequest->id)
            ->call('approve')->assertHasNoErrors();

        $staff->update(['name' => 'Aida Rahman']);
        $hou->update(['name' => 'Lim Mei Ling']);
        $ceo->update(['name' => 'Datuk Seri Hamid']);

        // The request, its Approval tab and its tracking log name them as they were.
        $transfer = $transfer->fresh();
        $request = $transfer->approvalRequest;
        $this->assertSame(['Aida', 'Lim Siew Peng', 'Datuk Hamid'], array_column($request->chain(), 'name'));
        $this->assertSame(['Lim Siew Peng', 'Datuk Hamid'], $request->steps->pluck('decided_by_name')->all());
        $this->assertSame(['Aida', 'Lim Siew Peng', 'Datuk Hamid'], array_column($transfer->activity(), 'by'));
        Livewire::actingAs($staff)->test(Notifications::class)->call('showRequest', $request->id)
            ->assertSee('Requested by Aida ·')->assertDontSee('Requested by Aida Rahman');

        // Searching finds them by those names, not by the new ones.
        $this->assertSame([1, 1, 0, 0], [
            ApprovalRequest::search('Datuk Hamid')->count(), ApprovalRequest::search('Aida')->count(),
            ApprovalRequest::search('Seri')->count(), ApprovalRequest::search('Rahman')->count(),
        ]);
        $this->assertSame([['approved'], ['verified'], ['requested'], 0, 0], [
            LocalTransfer::eventRows('', 'Datuk Hamid')->pluck('type')->all(), LocalTransfer::eventRows('', 'Siew Peng')->pluck('type')->all(), LocalTransfer::eventRows('', 'Aida')->pluck('type')->all(),
            LocalTransfer::eventRows('', 'Seri')->count(), LocalTransfer::eventRows('', 'Rahman')->count(),
        ]);
    }

    public function test_a_request_ended_before_the_ceo_keeps_who_ended_it_and_is_in_the_activity_logs(): void
    {
        $staff = User::factory()->create(['name' => 'Aida', 'role' => User::ROLE_STAFF]);
        $hou = $this->nameApprover('local_transfer', User::factory()->create(['name' => 'Lim Siew Peng']), 'hou_verified');
        User::factory()->ceo()->create(['name' => 'Datuk Hamid']);
        $transfer = $this->requestTransfer($staff, 'Hari Magar');

        $this->actingAs($hou);
        $transfer->approvalRequest->reject($hou, 'No quota left.');
        $hou->update(['name' => 'Lim Mei Ling']);

        $request = ApprovalRequest::sole();
        $this->assertSame(['rejected', 'Lim Siew Peng'], [$request->status, $request->decided_by_name]);
        $entry = ActivityLog::where('subject_type', $request->getMorphClass())->where('subject_id', $request->id)->where('action', 'updated')->sole();
        $this->assertSame([$hou->id, 'Lim Siew Peng', ['pending', 'rejected']], [$entry->user_id, $entry->user_name, $entry->fields['status']]);
        $this->assertSame("Local transfer {$transfer->reference_no} · approval request", $entry->subject_name);
        // It ends the transfer, ticked as done: that too is under the transfer, saying why
        $done = ActivityLog::where('subject_type', (new DoneMark)->getMorphClass())->sole();
        $this->assertSame(["Local transfer {$transfer->reference_no} · marked as done", $transfer->fresh()->done_note, 'local-transfer'],
            [$done->subject_name, $done->summary(), $done->module]);
    }
}
