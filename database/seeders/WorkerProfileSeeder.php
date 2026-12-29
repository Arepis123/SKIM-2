<?php

namespace Database\Seeders;

use App\Models\Contractor;
use App\Models\LocalTransfer;
use App\Models\Recruiter;
use App\Models\User;
use App\Models\Worker;
use App\Models\WorkerDocument;
use App\Support\OptionLists;
use App\Support\PhoneNumber;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * Worker details for every sample worker: biodata, next of kin, pay and contributions, skill and
 * compliance, employment terms, employer history (some moved by a local transfer) and documents.
 * Runs after OperationsSeeder so transfers can be linked to the workers they moved.
 */
class WorkerProfileSeeder extends Seeder
{
    private const STAFF = ['Aida Kamaruddin', 'Chong Mei Ling', 'Faizal Rahim', 'Lim Siew Peng', 'Farhana Zainal'];

    /** Users' ids by name, for documents' uploaders (staff with no account upload as a name only). */
    private ?array $userIds = null;

    /** Towns for place of birth and passport issue, per nationality (VdrSeeder uses them for biodata too). */
    public const TOWNS = [
        'Indonesia' => ['Medan', 'Pematang Siantar', 'Surabaya', 'Semarang', 'Mataram', 'Lombok Timur', 'Kupang'],
        'Bangladesh' => ['Dhaka', 'Comilla', 'Chittagong', 'Sylhet', 'Tangail', 'Mymensingh'],
        'Nepal' => ['Kathmandu', 'Pokhara', 'Butwal', 'Dhanusha', 'Morang'],
        'Myanmar' => ['Yangon', 'Mandalay', 'Mawlamyine', 'Bago'],
        'India' => ['Chennai', 'Tiruchirappalli', 'Madurai', 'Hyderabad'],
        'Vietnam' => ['Hanoi', 'Nghe An', 'Thanh Hoa', 'Ha Tinh'],
    ];

    /** Given names for next of kin (the family name is the worker's). */
    public const KIN = [
        'Indonesia' => ['Saut', 'Sri', 'Siti', 'Bambang', 'Dewi', 'Sutrisno'],
        'Bangladesh' => ['Md. Abul', 'Rokeya', 'Nasima', 'Md. Habib', 'Shirin'],
        'Nepal' => ['Man Bahadur', 'Sita', 'Kamala', 'Gopal', 'Laxmi'],
        'Myanmar' => ['Aye', 'Khin', 'Thein', 'Mya'],
        'India' => ['Murugan', 'Lakshmi', 'Selvi', 'Rajan'],
        'Vietnam' => ['Thi Lan', 'Van Hai', 'Thi Hoa', 'Van Minh'],
    ];

    public const RELATIONSHIPS = ['Father', 'Father', 'Mother', 'Wife', 'Wife', 'Brother', 'Sister'];

    /** A next of kin's mobile at home: the calling code and the start of a mobile number, 8 digits to follow. */
    private const KIN_MOBILE_PREFIXES = ['Indonesia' => '62812', 'Bangladesh' => '88017', 'Nepal' => '97798', 'Myanmar' => '959', 'India' => '9198', 'Vietnam' => '849'];

    private const BANKS = ['Maybank', 'CIMB Bank', 'Bank Islam', 'RHB Bank', 'BSN', 'Bank Rakyat'];

    /** Sample recruitment agencies in each source country (fictional). */
    private const RECRUITERS = [
        'Indonesia' => ['PT Karya Nusa Mandiri', 'PT Sumber Tenaga Sejahtera'],
        'Bangladesh' => ['Padma Overseas Manpower', 'Green Delta Recruiting'],
        'Nepal' => ['Annapurna Manpower Services', 'Sagarmatha Overseas'],
        'Myanmar' => ['Golden Delta Employment'],
        'India' => ['Coromandel Overseas Placement'],
        'Vietnam' => ['Song Hong Labour Supply'],
    ];

    private const STREETS = ['Jalan Abdullah', 'Jalan Perindustrian', 'Jalan Kenanga', 'Jalan Sentosa', 'Jalan Bunga Raya', 'Jalan Merdeka', 'Jalan Hang Tuah'];

    private const AREAS = ['Taman Sri Jaya', 'Taman Desa Indah', 'Kampung Baru', 'Taman Perindustrian', 'Taman Bukit Permai', 'Pekan Jabi'];

    /** Streets and villages for a made-up home address, per nationality. */
    private const HOME_PLACES = [
        'Indonesia' => ['Melati', 'Kenanga', 'Cempaka', 'Merdeka', 'Mawar'],
        'Bangladesh' => ['Charpara', 'Kashipur', 'Rampur', 'Shibpur'],
        'Nepal' => ['Bhimsen', 'Ganesh', 'Shanti', 'Jana'],
        'Myanmar' => ['Bogyoke', 'Thiri', 'Zay', 'Pyay'],
        'India' => ['Gandhi', 'Nehru', 'Kamaraj', 'Anna'],
        'Vietnam' => ['Dong Hoa', 'Xuan Lam', 'Phu Loc', 'An Binh'],
    ];

    /** Made-up quota approvals workers were applied for under before SKIM (as KDN/NNNNN/QBYYNNNNNN). */
    private const PAST_QUOTA_PREFIXES = [22140, 23517, 24806, 25391, 26754, 27218];

    /** A made-up home address in the worker's own country, written the way that country writes them. */
    public static function homeAddress(string $country): string
    {
        $towns = self::TOWNS[$country] ?? ['—'];
        $town = $towns[array_rand($towns)];
        $places = self::HOME_PLACES[$country] ?? ['Main'];
        $place = $places[array_rand($places)];
        $no = mt_rand(1, 120);

        return match ($country) {
            'Indonesia' => sprintf('Jl. %s No. %d, RT.%02d/RW.%03d, %s', $place, $no, mt_rand(1, 12), mt_rand(1, 20), $town),
            'Bangladesh' => "Vill. {$place}, P.O. {$town}, {$town} District",
            'Nepal' => "Ward No. {$no}, {$place} Tole, {$town}",
            'Vietnam' => "Hamlet {$no}, {$place} Commune, {$town}",
            default => "No. {$no}, {$place} Street, {$town}",
        };
    }

    /** Local transfers already linked to workers: id => workers moved. */
    private array $transferUse = [];

    /** Running number for transfers created here (LT-YYMM-9xxxx, clear of OperationsSeeder's numbers). */
    private int $newTransfers = 0;

    /** @var list<string> Work trade codes from Configuration > Labour > Work trades. */
    private array $tradeCodes = [];

    public function run(): void
    {
        $contractors = Contractor::whereIn('status', ['active', 'suspended'])->get()->keyBy('id');
        $transfers = LocalTransfer::where('status', 'completed')->orderBy('completed_at')->get()->groupBy('to_contractor_id');
        $this->tradeCodes = array_keys(OptionLists::codes('work-trades'));

        Worker::with('contractor')->orderBy('id')->each(function (Worker $w) use ($contractors, $transfers) {
            $this->profile($w);
            $this->employment($w, $contractors, $transfers);
            $this->documents($w);
        });
    }

    private function pick(array $list): mixed
    {
        return $list[array_rand($list)];
    }

    private function chance(int $percent): bool
    {
        return mt_rand(1, 100) <= $percent;
    }

    private function profile(Worker $w): void
    {
        $c = $w->contractor;
        $entered = $w->entered_at ?? today()->subYears(2);
        $family = str($w->name)->afterLast(' ')->toString();
        $trade = $this->chance(55) ? 'GW' : $this->pick($this->tradeCodes);
        $scc = $trade !== 'GW' && $this->chance(70) || $this->chance(15);
        $sccAt = $scc ? $this->between($entered, today()->subDays(10)) : null;
        $greenCardAt = $this->chance(88) ? $this->between($entered, today()->subDays(30)) : null;

        $w->update([
            'gender' => $this->chance(97) ? 'male' : 'female',
            // 19–40 when they came
            'date_of_birth' => $entered->copy()->subYears(mt_rand(19, 40))->subDays(mt_rand(0, 364)),
            'place_of_birth' => $this->pick(self::TOWNS[$w->nationality] ?? ['—']),
            'passport_issue_place' => $this->pick(self::TOWNS[$w->nationality] ?? ['—']),
            'old_passport_no' => $this->chance(15) ? chr(mt_rand(65, 90)).sprintf('%07d', mt_rand(0, 9999999)) : null,
            'phone' => PhoneNumber::international(sprintf('01%d-%d%06d', [2, 3, 4, 6, 7, 8, 9][mt_rand(0, 6)], mt_rand(1, 9), mt_rand(0, 999999))),
            'address_line1' => $this->chance(40) ? 'Rumah Kongsi, Lot '.mt_rand(1, 400) : 'No. '.mt_rand(1, 120).', '.$this->pick(self::STREETS).' '.mt_rand(1, 12),
            'address_line2' => $this->pick(self::AREAS),
            'address_line3' => $c->hq_city,
            'postcode' => $c->postcode,
            'state' => $c->state,
            'home_address' => self::homeAddress($w->nationality),

            'next_of_kin_name' => $this->pick(self::KIN[$w->nationality] ?? ['—']).' '.$family,
            'next_of_kin_relationship' => $this->pick(self::RELATIONSHIPS),
            'next_of_kin_phone' => $this->chance(70) ? PhoneNumber::international('+'.self::KIN_MOBILE_PREFIXES[$w->nationality].mt_rand(10000000, 99999999), null) : null,

            'salary' => $this->pick([1700, 1700, 1800, 1900, 2000, 2200, 2500]),
            'bank_draft_no' => $this->chance(25) ? 'BD'.mt_rand(100000, 999999) : null,
            'socso_no' => $this->chance(85) ? $entered->format('Ym').sprintf('%06d', mt_rand(0, 999999)) : null,
            'kwsp_no' => $this->chance(35) ? (string) mt_rand(10000000, 99999999) : null,

            'green_card_expires_at' => $greenCardAt?->copy()->addYears(2),

            // Contracts run with the permit; a few were never extended on record.
            'contract_expires_at' => $this->chance(85) ? $w->permit_expires_at : $entered->copy()->addYears(2),
            'recruiter_id' => $this->chance(80) && isset(self::RECRUITERS[$w->nationality]) ? Recruiter::named($this->pick(self::RECRUITERS[$w->nationality]), $w->nationality)->id : null,
            'person_in_charge' => $this->pick(self::STAFF),
            'jtk_submitted' => $jtk = $this->chance(60),
            'jtk_reference_no' => $jtk ? sprintf('JTK/60K/%s/%05d', $entered->format('Y'), mt_rand(1, 99999)) : null,
        ] + $this->vdrApplication($w, $entered));

        // Some have a second trade, now and then accredited too: each trade has its own skill certificate (SKK)
        $certificate = fn (string $code, ?Carbon $at) => ['code' => $code, 'accredited_at' => $at?->toDateString(),
            'certificate_no' => $at ? sprintf('SKK/%s/%s/%05d', $code, $at->format('Y'), mt_rand(1, 99999)) : null];
        $trades = [$certificate($trade, $sccAt)];
        if ($this->chance(12)) {
            $trades[] = $certificate($this->pick($this->tradeCodes), $this->chance(30) ? $this->between($entered, today()->subDays(10)) : null);
        }
        $w->setTrades($trades);

        // Most have a bank account; a few a second one
        $account = fn () => ['bank_name' => $this->pick(self::BANKS), 'account_no' => (string) mt_rand(100000000, 999999999).mt_rand(100, 999)];
        $w->setBankAccounts(match (true) {
            ! $this->chance(72) => [],
            $this->chance(6) => [$account(), $account()],
            default => [$account()],
        });
    }

    /**
     * The VDR application each worker came in on, as their record from the other system has it: the quota, FWCMS and
     * a Calling Visa issued two weeks to two months before entry, valid three months. A few records have none.
     *
     * @return array<string, mixed>
     */
    private function vdrApplication(Worker $w, Carbon $entered): array
    {
        if (! $this->chance(92)) {
            return [];
        }
        $visa = $entered->copy()->subDays(mt_rand(14, 60));

        return [
            'biodata_type' => ($this->chance(65) ? 'own' : 'clab').($w->type === 'outsource' ? '_outsource' : ''),
            'source_country' => $w->nationality,
            'quota_approval_no' => sprintf('KDN/%05d/QB%s%06d', $this->pick(self::PAST_QUOTA_PREFIXES), $visa->format('y'), mt_rand(100000, 999999)),
            'fwcms_ref' => sprintf('BPA/FWCMS/RDAW%010d', mt_rand(1000000000, 1999999999)),
            'cv_receipt_no' => sprintf('%s%07dG', $visa->format('y'), mt_rand(1000000, 9999999)),
            'cv_expires_at' => $visa->copy()->addMonths(3)->subDay(),
            'cv_fee_paid_at' => $visa->copy()->subDays(mt_rand(1, 6)),
        ];
    }

    /**
     * Every worker starts with a first employer on entry. About 1 in 7 (in Malaysia for over a year)
     * has since moved by local transfer, once or twice. Working back from the current contractor, each
     * move uses a completed transfer into that contractor with room for another worker when there is one
     * (its sending contractor becomes the previous employer), otherwise a new single-worker transfer.
     */
    private function employment(Worker $w, $contractors, $transfers): void
    {
        $entered = $w->entered_at ?? today()->subYears(2);
        $moves = $entered->lt(today()->subYear()) && $this->chance(15) ? ($this->chance(20) ? 2 : 1) : 0;

        // [contractor id, started, transfer id] from the current employer back to the first.
        $chain = [];
        $to = $w->contractor_id;
        $before = today()->subDays(20);
        for ($i = 0; $i < $moves; $i++) {
            $earliest = $entered->copy()->addMonths(4 * ($moves - $i));
            if ($earliest->gte($before)) {
                break;
            }

            $transfer = ($transfers[$to] ?? collect())->first(fn (LocalTransfer $t) => ($this->transferUse[$t->id] ?? 0) < $t->workers_count
                && $t->completed_at->between($earliest, $before) && $t->from_contractor_id !== $to);
            if (! $transfer) {
                $from = $this->pick($contractors->keys()->reject(fn ($id) => $id === $to)->values()->all());
                $on = $this->between($earliest, $before);
                $transfer = LocalTransfer::create([
                    'from_contractor_id' => $from,
                    'to_contractor_id' => $to,
                    'reference_no' => 'LT-'.$on->format('ym').'-9'.sprintf('%04d', ++$this->newTransfers),
                    'workers_count' => 1,
                    'status' => 'completed',
                    'submitted_at' => $on->copy()->subDays(mt_rand(4, 14)),
                    'completed_at' => $on,
                ]);
            }
            $this->transferUse[$transfer->id] = ($this->transferUse[$transfer->id] ?? 0) + 1;

            $chain[] = [$to, $transfer->completed_at, $transfer->id];
            $to = $transfer->from_contractor_id;
            $before = $transfer->completed_at->copy()->subDays(1);
        }
        $chain[] = [$to, $entered, null];

        // Oldest first: each employment ends when the next one starts.
        $chain = array_reverse($chain);
        foreach ($chain as $i => [$contractorId, $started, $transferId]) {
            $w->employments()->create([
                'contractor_id' => $contractorId,
                'local_transfer_id' => $transferId,
                'started_at' => $started,
                'ended_at' => $chain[$i + 1][1] ?? null,
            ]);
        }
    }

    /**
     * Documents on file, every version kept as the legacy system does: a work permit (PLKS), a photo and
     * a FOMEMA medical for each year (on entry and at each renewal), each passport, the contract (renewed
     * every two years), the entry record and visa, and the Green Card and SKK certificate when there is one.
     * Sample records only: there is no file behind them.
     */
    private function documents(Worker $w): void
    {
        $entered = $w->entered_at ?? today()->subYears(2);
        $expires = $w->permit_expires_at ?? today()->addYear();

        // Permit issue dates: yearly back from the current permit's expiry, down to the first one on entry.
        $issues = [];
        for ($d = $expires->copy()->subYear(); $d->gt($entered->copy()->addMonths(2)); $d->subYear()) {
            if ($d->lte(today())) {
                $issues[] = $d->copy();
            }
        }
        $issues[] = $entered->copy();
        $issues = array_reverse($issues);

        $rows = [];
        $add = function (string $type, Carbon $on, ?string $fileNo = null, ?string $description = null) use ($w, &$rows) {
            $sequence = count(array_filter($rows, fn ($r) => $r['type'] === $type)) + 1;
            $at = $on->copy()->min(today())->setTime(mt_rand(9, 17), mt_rand(0, 59));
            $by = $this->pick(self::STAFF);
            $rows[] = [
                'worker_id' => $w->id, 'type' => $type, 'sequence' => $sequence,
                'file_name' => WorkerDocument::storedName($w, $type, $sequence, $type === 'photo' || $type === 'green_card' ? 'jpg' : 'pdf'),
                'original_name' => null, 'file_no' => $fileNo, 'description' => $description,
                'size' => mt_rand(60, 2400) * 1024, 'path' => null,
                'uploaded_by' => $by, 'uploaded_by_id' => ($this->userIds ??= User::pluck('id', 'name')->all())[$by] ?? null,
                'uploaded_at' => $at, 'created_at' => $at, 'updated_at' => $at,
            ];
        };

        $add('passport', $entered->copy()->subDays(mt_rand(2, 20)), $w->old_passport_no ?? $w->passport_no);
        $add('photo', $entered->copy()->subDays(mt_rand(2, 20)));
        $add('entry', $entered->copy()->addDays(mt_rand(0, 3)));
        $add('other', $entered->copy()->subDays(mt_rand(5, 30)), null, 'Visa');

        foreach ($issues as $k => $issued) {
            $last = $k === count($issues) - 1;
            $until = $last ? $expires : $issues[$k + 1]->copy()->subDay();
            $permitNo = $last ? $w->permit_no : sprintf('EP%06d%09d%s%02d', mt_rand(0, 999999), mt_rand(0, 999999999), chr(mt_rand(65, 90)), mt_rand(0, 99));

            if ($k > 0) {
                $add('photo', $issued->copy()->subDays(mt_rand(3, 15)));
            }
            $add('medical', $issued->copy()->subDays(mt_rand(5, 25)));
            $add('permit', $issued->copy()->addDays(mt_rand(0, 7)), $permitNo, 'Valid until '.$until->format('d M Y'));
            if ($k % 2 === 0) {
                $add('contract', $issued->copy()->addDays(mt_rand(0, 10)));
            }
            // A renewed passport turns up at one of the renewals.
            if ($w->old_passport_no && $k === max(1, intdiv(count($issues), 2))) {
                $add('passport', $issued->copy()->subDays(mt_rand(10, 40)), $w->passport_no);
            }
        }

        if ($w->green_card_expires_at) {
            $add('green_card', $w->green_card_expires_at->copy()->subYears(2));
        }
        foreach ($w->trades()->whereNotNull('certificate_no')->get() as $trade) {
            $add('skill', $trade->accredited_at, $trade->certificate_no);
        }

        WorkerDocument::insert($rows);
    }

    private function between(Carbon $from, Carbon $to): Carbon
    {
        return $from->gte($to) ? $to->copy() : $from->copy()->addDays(mt_rand(0, (int) $from->diffInDays($to)));
    }
}
