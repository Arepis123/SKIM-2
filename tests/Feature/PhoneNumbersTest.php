<?php

namespace Tests\Feature;

use App\Models\Contractor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PhoneNumbersTest extends TestCase
{
    use RefreshDatabase;

    public function test_phones_kept_before_take_the_international_form_where_the_number_can_be_told(): void
    {
        // As legacy wrote them: Malaysia's code without the + (a Kuching landline, 082-123456)
        $contractor = Contractor::create([
            'clab_id' => 'CLAB000001', 'registration_no' => 'R1', 'name' => 'Mega Bina Sdn. Bhd.', 'ssm_no' => 'S1',
            'cidb_grade' => 'G4', 'cidb_expires_at' => today()->addYear(), 'state' => 'Selangor', 'hq_city' => 'Shah Alam',
            'pic_name' => 'Encik Izzat', 'phone' => '6082123456', 'workers' => 0, 'status' => 'active', 'registered_at' => '2026-01-01',
        ]);
        $twoNumbers = $contractor->directors()->create(['name' => 'Lim Wei Ming', 'ic_no' => '800101-14-5678', 'phone' => '012-111 2222 / 03-5555 6666']);
        $local = $contractor->directors()->create(['name' => 'Siti Aminah', 'ic_no' => '850505-10-1234', 'phone' => '03-5555 6666']);
        $worker = fn (string $passportNo, string $nationality, ?string $phone, ?string $nextOfKinPhone) => $contractor->workerRecords()->create([
            'name' => 'Worker '.$passportNo, 'passport_no' => $passportNo, 'nationality' => $nationality, 'type' => 'normal',
            'status' => 'active', 'substatus' => 'Hired', 'phone' => $phone, 'next_of_kin_phone' => $nextOfKinPhone,
        ]);
        // A next of kin's with its country's code (without the +, or 00); written the local way, from the worker's home
        // country unless shaped like a Malaysian mobile (even with the 0 left off); of a nationality not on the list, it
        // can't be told
        $workers = [
            $worker('P1', 'Bangladesh', '011-1537 8574', '880 1712 345678'),
            $worker('P2', 'Indonesia', '123456789', '0812 3456 7890'),
            $worker('P3', 'Indonesia', '-', '12-345 6789'),
            $worker('P4', 'Myanmar', null, '0065 9123 4567'),
            $worker('P5', 'Kazakhstan', null, '0701 234 5678'),
            $worker('P6', 'Nepal', null, '011-2345 6789'),
        ];

        (require database_path('migrations/2026_12_17_214355_convert_phone_numbers_to_international_form.php'))->up();

        $this->assertSame('+6082123456', $contractor->fresh()->phone);
        $this->assertSame(['012-111 2222 / 03-5555 6666', '+60355556666'], [$twoNumbers->fresh()->phone, $local->fresh()->phone]);
        $this->assertSame([
            ['+601115378574', '+8801712345678'],
            ['+60123456789', '+6281234567890'],
            ['-', '+60123456789'],
            [null, '+6591234567'],
            [null, '0701 234 5678'],
            [null, '+601123456789'],
        ], collect($workers)->map(fn ($w) => [$w->fresh()->phone, $w->fresh()->next_of_kin_phone])->all());
    }
}
