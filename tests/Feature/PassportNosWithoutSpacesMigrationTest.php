<?php

namespace Tests\Feature;

use App\Livewire\Labour\UploadWorkerDocuments;
use App\Models\Contractor;
use App\Models\PermitRenewal;
use App\Models\User;
use App\Models\Worker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/** The passport nos. saved while a space or small letters in them were kept as typed. */
class PassportNosWithoutSpacesMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_passport_nos_saved_as_typed_are_put_the_way_they_are_kept_and_match_again(): void
    {
        Storage::fake();
        $contractor = Contractor::create(['clab_id' => 'CLAB000001', 'registration_no' => 'R1', 'name' => 'Mega Bina Sdn. Bhd.', 'ssm_no' => 'S1', 'cidb_grade' => 'G4', 'cidb_expires_at' => today()->addYear(),
            'state' => 'Selangor', 'hq_city' => 'Shah Alam', 'pic_name' => 'Encik Izzat', 'phone' => '+60312345678', 'email' => 'office@example.com', 'workers' => 0, 'status' => 'active', 'membership_status' => 'active', 'membership_expires_at' => today()->addYear(), 'registered_at' => '2026-01-01']);
        $ram = $contractor->workerRecords()->create(['name' => 'Ram Bahadur Rai', 'passport_no' => 'n 2222222', 'old_passport_no' => 'N 1111111', 'nationality' => 'Nepal', 'permit_expires_at' => today()->addMonth()]);
        $hari = $contractor->workerRecords()->create(['name' => 'Hari Magar', 'passport_no' => 'N3333333', 'nationality' => 'Nepal']);
        $ram->pastPassports()->create(['passport_no' => 'N 0000000']);
        $scan = $ram->documents()->create(['type' => 'passport', 'sequence' => 1, 'file_name' => 'N 1111111_PASSPORT_1.pdf', 'size' => 1, 'uploaded_by' => 'Aida', 'file_no' => 'N 1111111', 'uploaded_at' => now()]);
        $note = $ram->documents()->create(['type' => 'other', 'sequence' => 1, 'file_name' => 'Note.pdf', 'size' => 1, 'uploaded_by' => 'Aida', 'file_no' => 'Ref 12 a', 'uploaded_at' => now()]);
        $renewal = PermitRenewal::create(['workorder_no' => '1/12/26', 'contractor_id' => $contractor->id, 'branch' => 'KL', 'status' => 'draft', 'submitted_at' => today(), 'created_by' => 'Aida', 'sender_name' => 'Izzat', 'sender_phone' => '+60123456789']);
        $renewal->addWorkers([$ram]);
        $renewal->workers()->update(['new_passport_no' => 'n 4444444']);
        $changed = $hari->fresh()->updated_at;

        // Run where it stands among the migrations: before the biodata left its own table
        $later = include database_path('migrations/2026_12_29_215257_move_biodata_onto_vdr_batch_workers.php');
        $later->down();
        (include database_path('migrations/2026_12_29_092440_save_passport_nos_without_spaces.php'))->up();
        $later->up();

        $this->assertSame(['N2222222', 'N1111111'], [$ram->fresh()->passport_no, $ram->fresh()->old_passport_no]);
        $this->assertSame(['N0000000'], $ram->pastPassports()->pluck('passport_no')->all()); // the same passport: none is added
        $this->assertSame(['N1111111', 'Ref 12 a'], [$scan->fresh()->file_no, $note->fresh()->file_no]);
        $this->assertSame(['N2222222', 'N4444444'], [$renewal->workers()->sole()->passport_no, $renewal->workers()->sole()->new_passport_no]);
        $this->assertSame(['N3333333', true], [$hari->fresh()->passport_no, $changed->equalTo($hari->fresh()->updated_at)]);

        // A copy of their passport is one of the passport on record: no question whether it is a new one
        Livewire::actingAs(User::factory()->create())->test(UploadWorkerDocuments::class, ['worker' => $ram->fresh()])
            ->set('incoming', [UploadedFile::fake()->create('passport.pdf', 200, 'application/pdf')])->set('uploads.0.type', 'passport')->set('uploads.0.file_no', 'N 2222222')
            ->call('submit')->assertHasNoErrors();
        $this->assertSame('N2222222', Worker::find($ram->id)->passport_no);
    }
}
