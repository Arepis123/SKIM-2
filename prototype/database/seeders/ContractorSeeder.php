<?php

namespace Database\Seeders;

use App\Models\Contractor;
use Illuminate\Database\Seeder;

/** Sample contractors for the prototype (fictional companies, deterministic data). */
class ContractorSeeder extends Seeder
{
    public function run(): void
    {
        mt_srand(2026);

        $names = [
            'Bina Jaya Construction', 'Teguh Maju Engineering', 'Sinar Gemilang Builders', 'Mega Struktur Holdings',
            'Puncak Bumi Development', 'Indah Konkrit Works', 'Cahaya Timur Contractors', 'Kukuh Bina Resources',
            'Seri Mutiara Engineering', 'Tiang Utama Construction', 'Harmoni Bina Projects', 'Permata Jalan Builders',
            'Delta Bina Infra', 'Gagah Perkasa Construction', 'Alam Hijau Landscape & Civil', 'Wawasan Teknik Builders',
            'Benteng Kota Engineering', 'Lestari Bina Construction', 'Utara Jaya Contractors', 'Samudera Struktur',
            'Pelangi Bina Works', 'Kencana Infra Development', 'Bukit Tinggi Builders', 'Mahkota Bina Engineering',
            'Restu Maju Construction', 'Kristal Konkrit Industries', 'Jambatan Emas Civil Works', 'Selatan Bina Resources',
            'Nusantara Teknik Construction', 'Andalan Bina Projects', 'Cemerlang Struktur Builders', 'Zenith Bina Engineering',
            'Gemilang Kota Contractors', 'Tunas Bina Development', 'Sri Kenanga Construction', 'Bayu Timur Engineering',
            'Dinamik Bina Works', 'Sempurna Infra Builders', 'Rimba Jaya Civil', 'Prima Struktur Construction',
        ];
        $suffixes = ['Sdn. Bhd.', 'Sdn. Bhd.', 'Sdn. Bhd.', 'Enterprise', 'Bhd.'];
        // CLAB serves contractors in Peninsular (West) Malaysia only.
        $cities = [
            'Selangor' => ['Shah Alam', 'Petaling Jaya', 'Klang', 'Subang Jaya', 'Kajang'],
            'Kuala Lumpur' => ['Cheras', 'Kepong', 'Setapak', 'Bangsar'],
            'Johor' => ['Johor Bahru', 'Batu Pahat', 'Muar', 'Kluang'],
            'Pulau Pinang' => ['George Town', 'Butterworth', 'Bayan Lepas'],
            'Perak' => ['Ipoh', 'Taiping', 'Teluk Intan'],
            'Negeri Sembilan' => ['Seremban', 'Nilai', 'Port Dickson'],
            'Melaka' => ['Ayer Keroh', 'Alor Gajah'],
            'Pahang' => ['Kuantan', 'Temerloh', 'Bentong'],
            'Kedah' => ['Alor Setar', 'Sungai Petani', 'Kulim'],
            'Perlis' => ['Kangar', 'Arau'],
            'Terengganu' => ['Kuala Terengganu', 'Kemaman'],
            'Kelantan' => ['Kota Bharu', 'Pasir Mas'],
            'Putrajaya' => ['Presint 9', 'Presint 15'],
        ];
        $states = array_keys($cities);
        $people = ['Ahmad Faizal', 'Nurul Huda', 'Tan Wei Ming', 'Siti Aishah', 'Rajesh Kumar', 'Lim Chee Keong', 'Mohd Hafiz', 'Nor Azlina', 'Wong Kar Wai', 'Kavitha Devi', 'Azman Ismail', 'Chong Mei Ling', 'Zulkifli Hassan', 'Farah Nadia', 'Muthu Samy', 'Lee Siew Lan'];
        $statuses = ['active', 'active', 'active', 'active', 'active', 'pending', 'pending', 'suspended', 'expired'];

        foreach ($names as $i => $name) {
            $suffix = $suffixes[mt_rand(0, count($suffixes) - 1)];
            $state = $states[mt_rand(0, count($states) - 1)];
            $city = $cities[$state][mt_rand(0, count($cities[$state]) - 1)];

            // Dates are relative to today so the sample data never drifts into the future.
            $registered = today()->subDays(mt_rand(30, 8 * 365));
            $status = $statuses[mt_rand(0, count($statuses) - 1)];

            // Membership terms are seeded by ContractorRecordsSeeder, which sets the expiry date and status.
            // Pending contractors have no membership yet.
            $membershipExpiry = null;
            $membershipStatus = $status === 'pending' ? 'pending' : 'active';
            $year = $registered->year;

            Contractor::updateOrCreate(
                ['registration_no' => sprintf('CLAB-%d-%05d', $year, 1000 + $i * 37)],
                [
                    'clab_id' => sprintf('CLAB%06d', 4800 + $i * 99),
                    'name' => "$name $suffix",
                    'ssm_no' => sprintf('%d%02d%06d', mt_rand(2005, 2022), mt_rand(1, 3), mt_rand(1000, 999999)),
                    'cidb_grade' => 'G'.mt_rand(1, 7),
                    'cidb_expires_at' => today()->addDays(mt_rand(-90, 900))->toDateString(),
                    'state' => $state,
                    'hq_city' => $city,
                    'membership_status' => $membershipStatus,
                    'membership_expires_at' => $membershipExpiry?->toDateString(),
                    'pic_name' => $people[mt_rand(0, count($people) - 1)],
                    'phone' => sprintf('01%d-%03d %04d', mt_rand(0, 9), mt_rand(100, 999), mt_rand(0, 9999)),
                    'status' => $status,
                    'registered_at' => $registered->toDateString(),
                ]
            );
        }
    }
}
