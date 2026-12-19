<?php

namespace Database\Seeders;

use App\Models\LeaveApplication;
use App\Models\User;
use App\Models\Worker;
use App\Models\WorkerDocument;
use App\Support\OptionLists;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * Labour module sample data: a status history entry for every worker who has left, and about
 * 60 home-leave applications across the last six months and the coming weeks, in every state.
 */
class LabourSeeder extends Seeder
{
    private const STAFF = ['Aida Kamaruddin', 'Chong Mei Ling', 'Faizal Rahim', 'Lim Siew Peng'];

    /** Substatus => the document that supports it: its type and, under Others, what it is. A runaway has a police report. */
    private const SUPPORTING_DOCUMENTS = [
        'Death' => ['other', 'Death Certificate'],
        'Runaway' => ['police_report', null], 'Com-Runaway' => ['police_report', null], 'Unfit-Runaway' => ['police_report', null],
        'Runaway-VDR' => ['police_report', null], 'Runaway-Rekab' => ['police_report', null],
        'Cancel Permit' => ['other', 'Cancel Permit'], 'Cancel Permit (6P)' => ['other', 'Cancel Permit'],
    ];

    /** Police district HQs (IPD) a sample police report is lodged at. */
    private const POLICE_STATIONS = ['Sentul', 'Cheras', 'Kajang', 'Klang Utara', 'Petaling Jaya'];

    private const DESTINATIONS = [
        'Indonesia' => ['Surabaya', 'Medan', 'Lombok', 'Semarang'], 'Bangladesh' => ['Dhaka', 'Chittagong', 'Sylhet'],
        'Nepal' => ['Kathmandu', 'Pokhara', 'Butwal'], 'Myanmar' => ['Yangon', 'Mandalay'], 'India' => ['Chennai', 'Tiruchirappalli'],
        'Vietnam' => ['Hanoi', 'Nghe An', 'Thanh Hoa'],
    ];

    /** Most workers fly out of KLIA; Indonesians sometimes take the ferry, Thais and Myanmar workers sometimes go by land. */
    private function travel(Worker $worker): array
    {
        $transport = match (true) {
            $worker->nationality === 'Indonesia' && mt_rand(1, 4) === 1 => 'ferry',
            in_array($worker->nationality, ['Thailand', 'Myanmar'], true) && mt_rand(1, 3) === 1 => 'land',
            default => 'flight',
        };
        $points = LeaveApplication::TRANSPORTS[$transport]['exit_points'];

        return [
            'transport' => $transport,
            'exit_point' => $transport === 'flight' ? $points[mt_rand(1, 10) <= 7 ? 0 : mt_rand(1, 3)] : $points[array_rand($points)],
        ];
    }

    public function run(): void
    {
        // Workers who left: record how they got there, with the supporting document where there is one.
        $userIds = User::pluck('id', 'name');
        Worker::where('status', 'inactive')->get()->each(function (Worker $w) use ($userIds) {
            $change = $w->statusChanges()->create([
                'from_status' => 'active', 'from_substatus' => 'Hired', 'to_status' => 'inactive', 'to_substatus' => $w->substatus,
                'reason' => 'Reported by the contractor.', 'changed_by' => self::STAFF[array_rand(self::STAFF)],
                'changed_at' => today()->subDays(mt_rand(5, 200))->setTime(mt_rand(9, 17), mt_rand(0, 59)),
            ]);

            $supporting = self::SUPPORTING_DOCUMENTS[$w->substatus] ?? null;
            if ($supporting) {
                [$type, $description] = $supporting;
                $reportNo = null;
                if ($type === 'police_report') {
                    $station = self::POLICE_STATIONS[array_rand(self::POLICE_STATIONS)];
                    $reportNo = Str::upper(Str::before($station, ' ')).'/'.sprintf('%06d', mt_rand(20000, 89999)).'/'.$change->changed_at->format('y');
                    $description = 'Lodged '.$change->changed_at->format('d M Y').' at IPD '.$station;
                }
                $sequence = WorkerDocument::nextSequence($w, $type);
                $w->documents()->create([
                    'type' => $type, 'sequence' => $sequence, 'file_no' => $reportNo, 'description' => $description,
                    'file_name' => WorkerDocument::storedName($w, $type, $sequence, 'pdf'),
                    'size' => mt_rand(80, 900) * 1024, 'path' => null,
                    'uploaded_by' => $change->changed_by, 'uploaded_by_id' => $userIds[$change->changed_by] ?? null, 'uploaded_at' => $change->changed_at,
                ]);
            }
        });

        $workers = Worker::where('status', 'active')->whereDate('permit_expires_at', '>', today()->addDays(60))
            ->whereDate('passport_expires_at', '>', today()->addDays(60))->inRandomOrder()->limit(60)->get();

        $reasons = OptionLists::values('leave-reasons');

        foreach ($workers as $i => $worker) {
            // Spread leave from 6 months ago to 5 weeks ahead.
            $from = today()->subDays(180)->addDays((int) round($i * 215 / max(1, $workers->count() - 1)));
            $returnBy = $from->copy()->addDays(mt_rand(10, 45));
            $applied = $from->copy()->subDays(mt_rand(7, 25))->setTime(mt_rand(9, 17), mt_rand(0, 59))->min(now());
            $decided = $applied->copy()->addDays(mt_rand(1, 3))->min(now());
            $by = self::STAFF[array_rand(self::STAFF)];

            [$status, $returned] = match (true) {
                mt_rand(1, 15) === 1 => ['rejected', null],
                mt_rand(1, 15) === 1 => ['cancelled', null],
                $from->gt(today()->addDays(7)) && mt_rand(0, 1) === 1 => ['pending', null],
                $returnBy->lt(today()) => ['approved', mt_rand(1, 10) === 1 ? null : $returnBy->copy()->subDays(mt_rand(0, 3))->max($from)],
                default => ['approved', null],
            };

            $leave = LeaveApplication::create([
                'worker_id' => $worker->id,
                'contractor_id' => $worker->contractor_id,
                'reason' => $reasons[mt_rand(0, 3) === 0 ? mt_rand(1, count($reasons) - 1) : 0],
                'destination' => (self::DESTINATIONS[$worker->nationality] ?? ['Home'])[array_rand(self::DESTINATIONS[$worker->nationality] ?? ['Home'])].', '.$worker->nationality,
                'leave_from' => $from, 'return_by' => $returnBy,
                ...$this->travel($worker),
                'status' => $status, 'applied_by' => $by, 'applied_at' => $applied,
                'decided_by' => $status === 'pending' ? null : self::STAFF[array_rand(self::STAFF)],
                'decided_at' => $status === 'pending' ? null : $decided,
                'decision_note' => match ($status) {
                    'rejected' => 'Contractor needs the worker on site until the project handover.',
                    'cancelled' => 'Worker decided not to travel.',
                    default => null,
                },
                'returned_at' => $returned,
            ]);
            $leave->assignReferenceNo($applied);
        }
    }
}
